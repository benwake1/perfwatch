<?php

namespace Tests\Feature;

use App\Console\Commands\SendRegressionAlerts;
use App\Models\Deploy;
use App\Models\Site;
use App\Models\User;
use App\Support\AlertWebhook;
use App\Support\ClickHouse;
use App\Support\LabRegressions;
use App\Support\NearMisses;
use App\Support\Regressions;
use App\Support\SystemStatus;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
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

    /** Lab runs of / on mobile, newest last: one per hour ending an hour ago. */
    private function labRuns(Site $site, array $scores, array $tbts): void
    {
        $n = count($scores);
        $values = [];
        foreach ($scores as $i => $score) {
            $ago = $n - $i;
            $values[] = "({$site->id}, now() - INTERVAL $ago HOUR, 'https://shop.example/', '/', 'mobile', 1, $score, 2000, {$tbts[$i]}, '', '', '', 'local')";
        }
        self::clickhouse('INSERT INTO lab_runs (site_id, run_at, url, path, device, runs, score, lcp, tbt, lcp_element, opportunities, error, source) VALUES '.implode(', ', $values));
    }

    private function mailToArray(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'array']]);
    }

    private function sent(): array
    {
        return app('mailer')->getSymfonyTransport()->messages()->all();
    }

    private function site(string $name = 'Shop'): Site
    {
        return Site::create(['name' => $name, 'origin' => 'https://'.strtolower($name).'.example']);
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

    public function test_near_misses_say_why(): void
    {
        $v = Regressions::verdict('lcp', 2900, 500, 2500, 2000);
        $this->assertSame('near', $v['status']);
        $this->assertSame('16% worse (alerts at 20%)', $v['why']);
        $this->assertSame('only 40 page views in the last day (needs 100)', Regressions::verdict('lcp', 4000, 40, 2500, 2000)['why']);
        $this->assertSame('still good', Regressions::verdict('lcp', 2400, 500, 1500, 2000)['why']);
        $this->assertSame('ok', Regressions::verdict('lcp', 2600, 500, 2500, 2000)['status'], 'Under the near-miss line');
    }

    public function test_thresholds_come_from_config(): void
    {
        $this->assertNull(Regressions::judge('lcp', 2900, 500, 2500, 2000));
        config(['perf.alerts.min_change' => 0.1]);
        $this->assertSame('ni', Regressions::judge('lcp', 2900, 500, 2500, 2000)['rating']);
        config(['perf.alerts.min_views_recent' => 1000]);
        $this->assertNull(Regressions::judge('lcp', 2900, 500, 2500, 2000));
    }

    public function test_lab_rule(): void
    {
        $base = [91, 92, 90, 93, 91, 92, 90, 91, 92, 93];
        $this->assertSame('alert', LabRegressions::verdict('score', [70, 72, 68], $base, 3, 10)['status']);
        // One slow run in three: the median ignores it.
        $this->assertSame('ok', LabRegressions::verdict('score', [60, 91, 92], $base, 3, 10)['status']);
        $this->assertSame('down 7 points (alerts at 10)', LabRegressions::verdict('score', [85, 86, 85], $base, 3, 10)['why']);
        // Not enough history yet.
        $this->assertNull(LabRegressions::verdict('score', [70, 72, 68], [91, 92], 3, 10));

        $this->assertSame('poor', LabRegressions::verdict('tbt', [900, 950, 880], array_fill(0, 10, 150), 3, 10)['rating']);
        config(['perf.alerts.lab.min_absolute.tbt' => 100]);
        $this->assertSame('still good', LabRegressions::verdict('tbt', [190, 180, 185], array_fill(0, 10, 50), 3, 10)['why']);
        config(['perf.alerts.lab.min_absolute.tbt' => 200]);
        $this->assertSame('only 150 ms worse (alerts at 200 ms)', LabRegressions::verdict('tbt', [400, 400, 400], array_fill(0, 10, 250), 3, 10)['why']);
    }

    public function test_lab_regression_is_emailed(): void
    {
        $this->mailToArray();
        $site = $this->site();
        $this->labRuns($site, [...array_fill(0, 10, 92), 70, 71, 69], [...array_fill(0, 10, 150), 900, 950, 880]);
        User::create(['name' => 'Ann', 'email' => 'ann@example.test', 'password' => 'secret-password', 'role' => 'viewer', 'alerts' => true]);

        $this->artisan('perf:regressions')->assertSuccessful();
        $this->artisan('perf:regressions')->assertSuccessful();

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $msg = $sent[0]->getOriginalMessage();
        $this->assertSame('Shop: lab tests got worse', $msg->getSubject());
        $this->assertStringContainsString('- / on mobile: score 92 → 70 (now needs improvement), TBT 150 ms → 900 ms (now poor)', $msg->getTextBody());
    }

    public function test_people_only_get_the_sites_they_picked(): void
    {
        $this->mailToArray();
        $shop = $this->site();
        $blog = $this->site('Blog');
        $this->views($shop, 700, 8 * 24, 24, 2000, 150, 0.05);
        $this->views($shop, 200, 24, 0, 3600, 150, 0.05);
        User::create(['name' => 'Ann', 'email' => 'ann@example.test', 'password' => 'secret-password', 'role' => 'viewer', 'alerts' => true, 'alert_sites' => [$blog->id]]);
        User::create(['name' => 'Cy', 'email' => 'cy@example.test', 'password' => 'secret-password', 'role' => 'viewer', 'alerts' => true, 'alert_sites' => [$shop->id]]);
        User::create(['name' => 'Di', 'email' => 'di@example.test', 'password' => 'secret-password', 'role' => 'viewer', 'alerts' => true]);

        $this->artisan('perf:regressions')->assertSuccessful();

        $to = array_map(fn ($a) => $a->getAddress(), $this->sent()[0]->getOriginalMessage()->getTo());
        $this->assertSame(['cy@example.test', 'di@example.test'], $to);
    }

    public function test_webhook_gets_every_site_even_with_nobody_opted_in(): void
    {
        Http::fake(['hooks.slack.com/*' => Http::response('ok')]); // ClickHouse calls still go through
        AlertWebhook::save('https://hooks.slack.com/services/T0/B0/xyz');
        $site = $this->site();
        $this->views($site, 700, 8 * 24, 24, 2000, 150, 0.05);
        $this->views($site, 200, 24, 0, 3600, 150, 0.05);

        $this->artisan('perf:regressions')->assertSuccessful();

        $posts = Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'hooks.slack.com'));
        $this->assertCount(1, $posts);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'hooks.slack.com') && str_starts_with($r['text'], "*Shop: LCP got worse*\n")
            && str_contains($r['text'], '2.00 s → 3.60 s') && ! str_contains($r['text'], 'your PerfWatch account'));
    }

    public function test_webhook_payloads(): void
    {
        $this->assertSame('teams', AlertWebhook::kind('https://prod-12.westeurope.logic.azure.com/workflows/abc'));
        $this->assertSame('teams', AlertWebhook::kind('https://acme.webhook.office.com/webhookb2/abc'));
        $this->assertSame('discord', AlertWebhook::kind('https://discord.com/api/webhooks/1/abc'));
        $this->assertSame('other', AlertWebhook::kind('https://example.com/hook'));

        $card = AlertWebhook::payload('teams', 'Title', "a\nb")['attachments'][0]['content'];
        $this->assertSame('AdaptiveCard', $card['type']);
        $this->assertSame("a\n\nb", $card['body'][1]['text']);
        $this->assertSame('hooks.slack.com/…wxyz', AlertWebhook::mask('https://hooks.slack.com/services/T/B/wxyz'));
    }

    public function test_near_misses_show_on_the_status_page(): void
    {
        $site = $this->site();
        $this->views($site, 700, 8 * 24, 24, 2500, 150, 0.05);
        $this->views($site, 200, 24, 0, 2900, 150, 0.05);
        User::create(['name' => 'Ann', 'email' => 'ann@example.test', 'password' => 'secret-password', 'role' => 'viewer', 'alerts' => true]);

        $this->artisan('perf:regressions')->assertSuccessful();
        $this->assertCount(1, NearMisses::all());

        Redis::shouldReceive('get')->andReturn((string) time());
        Redis::shouldReceive('llen')->andReturn(0);
        Redis::shouldReceive('ping')->andReturn(true);
        Redis::shouldReceive('mget')->andReturnUsing(fn (array $keys) => array_fill(0, count($keys), (string) time()));
        $help = collect(SystemStatus::check()['checks'])->firstWhere('key', 'job-regressions')['help'];
        $this->assertStringContainsString('It alerts at 20% worse', $help);
        $this->assertStringContainsString('Near misses in the last 7 days (1): Shop LCP 2.50 s → 2.90 s: 16% worse (alerts at 20%).', $help);
    }

    public function test_choosing_alert_sites(): void
    {
        $user = $this->viewer();
        $shop = $this->site();
        $this->actingAs($user)->put(route('account.alerts'), ['sites' => [$shop->id]])->assertSessionHas('status', 'Alerts limited to Shop.');
        $this->assertSame([$shop->id], $user->fresh()->alert_sites);
        $this->actingAs($user)->put(route('account.alerts'), ['sites' => null])->assertSessionHas('status', 'You get alerts for every site.');
        $this->assertNull($user->fresh()->alert_sites);
        $this->actingAs($user)->put(route('account.alerts'), ['sites' => [99999]])->assertSessionHasErrors('sites.0');
    }

    public function test_saving_a_webhook_posts_a_hello_first(): void
    {
        Http::fake([
            'hooks.slack.com/services/good' => Http::response('ok'),
            'hooks.slack.com/services/bad' => Http::response('invalid_token', 403),
        ]);
        $admin = $this->admin();

        $this->actingAs($admin)->put(route('settings.webhook'), ['url' => 'https://hooks.slack.com/services/bad'])
            ->assertSessionHasErrors(['url' => "Couldn't post to that address: The webhook answered 403: invalid_token"]);
        $this->assertNull(AlertWebhook::url());

        $this->actingAs($admin)->put(route('settings.webhook'), ['url' => 'https://hooks.slack.com/services/good'])
            ->assertSessionHas('status', 'Saved, and a test message was posted to Slack.');
        $this->assertSame('https://hooks.slack.com/services/good', AlertWebhook::url());

        $this->actingAs($admin)->put(route('settings.webhook'), ['url' => 'http://hooks.slack.com/x'])->assertSessionHasErrors('url');
        $this->actingAs($this->viewer())->put(route('settings.webhook'), ['remove' => 1])->assertForbidden();
        $this->actingAs($admin)->put(route('settings.webhook'), ['remove' => 1]);
        $this->assertNull(AlertWebhook::url());
    }

    public function test_account_toggle(): void
    {
        $user = $this->viewer();
        $this->actingAs($user)->put(route('account.alerts'), ['alerts' => 1])->assertSessionHas('status');
        $this->assertTrue($user->fresh()->alerts);
    }
}
