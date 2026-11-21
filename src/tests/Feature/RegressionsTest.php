<?php

namespace Tests\Feature;

use App\Console\Commands\SendRegressionAlerts;
use App\Models\Deploy;
use App\Models\Site;
use App\Models\User;
use App\Support\ClickHouse;
use App\Support\Regressions;
use Tests\TestCase;

/** Emailing people when a site's Core Web Vitals clearly get worse, and only then. */
class RegressionsTest extends TestCase
{
    /** $n page views at a fixed LCP/INP/CLS, spread over [$fromAgo, $toAgo) hours ago. */
    private function views(Site $site, int $n, int $fromAgo, int $toAgo, float $lcp, float $inp, float $cls): void
    {
        $span = ($fromAgo - $toAgo) * 3600;
        self::clickhouse("
            INSERT INTO pageviews (site_id, pv_id, started_at, received_at, url, path, sample_rate, lcp, inp, cls)
            SELECT {$site->id}, concat('t-', toString(number), '-{$fromAgo}'),
                   now() - INTERVAL {$fromAgo} HOUR + INTERVAL intDiv(number * {$span}, {$n}) SECOND, now(),
                   'https://shop.example/', '/', 1, {$lcp}, {$inp}, {$cls}
            FROM numbers({$n})
        ");
    }

    private function site(): Site
    {
        return Site::create(['name' => 'Shop', 'origin' => 'https://shop.example']);
    }

    public function test_the_rule(): void
    {
        // 2.4 s to 3.2 s: 33% worse and now needs improvement.
        $this->assertSame('ni', Regressions::judge('lcp', 3200, 500, 2400, 2000)['rating']);
        // Worse, but still good: not worth an email.
        $this->assertNull(Regressions::judge('lcp', 2400, 500, 1500, 2000));
        // Too few page views either side.
        $this->assertNull(Regressions::judge('lcp', 5000, 50, 2400, 2000));
        $this->assertNull(Regressions::judge('lcp', 5000, 500, 2400, 100));
        // Big relative change in a tiny number.
        $this->assertNull(Regressions::judge('cls', 0.12, 500, 0.1, 2000));
        // Small relative change.
        $this->assertNull(Regressions::judge('inp', 330, 500, 300, 2000));
        $this->assertSame('poor', Regressions::judge('inp', 600, 500, 300, 2000)['rating']);
    }

    public function test_detects_a_regression_with_its_release(): void
    {
        $site = $this->site();
        $this->views($site, 700, 8 * 24, 24, 2000, 150, 0.05);
        $this->views($site, 200, 24, 0, 3600, 150, 0.05);
        Deploy::create(['site_id' => $site->id, 'release' => 'v4.1.0', 'kind' => 'release', 'deployed_at' => now()->subHours(20)]);

        $found = Regressions::detect($site, ClickHouse::make());
        $this->assertCount(1, $found);
        $this->assertSame('lcp', $found[0]['metric']);
        $this->assertSame('v4.1.0', $found[0]['release']['name']);
    }

    public function test_steady_site_is_quiet(): void
    {
        $site = $this->site();
        $this->views($site, 700, 8 * 24, 24, 3000, 250, 0.15);
        $this->views($site, 200, 24, 0, 3100, 260, 0.15);

        $this->assertSame([], Regressions::detect($site, ClickHouse::make()));
    }

    public function test_alert_email_goes_once_to_people_who_opted_in(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'array']]);
        $site = $this->site();
        $this->views($site, 700, 8 * 24, 24, 2000, 150, 0.05);
        $this->views($site, 200, 24, 0, 3600, 150, 0.05);
        User::create(['name' => 'Ann', 'email' => 'ann@example.test', 'password' => 'secret-password', 'role' => 'viewer', 'alerts' => true]);
        User::create(['name' => 'Bo', 'email' => 'bo@example.test', 'password' => 'secret-password', 'role' => 'viewer']);

        $this->artisan('perf:regressions')->assertSuccessful();
        $this->artisan('perf:regressions')->assertSuccessful(); // same regression an hour later

        $sent = app('mailer')->getSymfonyTransport()->messages();
        $this->assertCount(1, $sent);
        $msg = $sent[0]->getOriginalMessage();
        $this->assertSame('Shop: LCP got worse', $msg->getSubject());
        $this->assertSame(['ann@example.test'], array_map(fn ($a) => $a->getAddress(), $msg->getTo()));
        $this->assertStringContainsString('2.00 s → 3.60 s', $msg->getTextBody());
    }

    public function test_message_reads_well(): void
    {
        $site = $this->site();
        [$subject, $body] = SendRegressionAlerts::message($site, [
            ['metric' => 'lcp', 'before' => 2400, 'after' => 3300, 'change' => 0.375, 'rating' => 'ni', 'release' => null],
            ['metric' => 'inp', 'before' => 180, 'after' => 520, 'change' => 1.89, 'rating' => 'poor', 'release' => null],
        ]);
        $this->assertSame('Shop: LCP and INP got worse', $subject);
        $this->assertStringContainsString('(38% worse, now needs improvement)', $body);
        $this->assertStringContainsString('(189% worse, now poor)', $body);
        $this->assertStringNotContainsString('Release', $body);
    }

    public function test_account_toggle(): void
    {
        $user = $this->viewer();
        $this->actingAs($user)->put(route('account.alerts'), ['alerts' => 1])->assertSessionHas('status');
        $this->assertTrue($user->fresh()->alerts);
    }
}
