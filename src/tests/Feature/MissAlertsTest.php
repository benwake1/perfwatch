<?php

namespace Tests\Feature;

use App\Models\AlertState;
use App\Models\Site;
use App\Models\User;
use App\Support\AlertWebhook;
use App\Support\Uptime;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** A site's own webhook, and alerts when a lab budget or field target is missed or met again. */
class MissAlertsTest extends TestCase
{
    private const GLOBAL = 'https://hooks.slack.com/services/T0/B0/global';

    private const OWN = 'https://hooks.slack.com/services/T1/B1/siteown';

    private function site(array $extra = []): Site
    {
        return Site::create(['name' => 'Shop', 'origin' => 'https://shop.example'] + $extra);
    }

    /** Email as it would really go (the array transport records it), and one user who wants alerts. */
    private function mailOn(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'array']]);
        User::create(['name' => 'Al', 'email' => 'al@example.test', 'password' => 'secret-password', 'role' => 'viewer', 'alerts' => true]);
    }

    private function subjects(): array
    {
        return array_map(fn ($m) => $m->getOriginalMessage()->getSubject(), app('mailer')->getSymfonyTransport()->messages()->all());
    }

    /** Hook URLs posted to, in order. */
    private function posted(): array
    {
        return Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'hooks.slack.com'))
            ->map(fn ($pair) => $pair[0]->url())->values()->all();
    }

    private function postedTexts(): array
    {
        return Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'hooks.slack.com'))
            ->map(fn ($pair) => $pair[0]['text'])->values()->all();
    }

    // ----- Per-site webhook -------------------------------------------------

    public function test_site_webhook_in_addition_to_the_global_one(): void
    {
        Mail::fake();
        Http::fake(['hooks.slack.com/*' => Http::response('ok')]);
        AlertWebhook::save(self::GLOBAL);
        $site = $this->site(['alert_webhook' => self::OWN, 'alert_webhook_mode' => 'also']);

        Uptime::tell($site, 'Shop is down', 'x');

        $this->assertSame([self::OWN, self::GLOBAL], $this->posted());
    }

    public function test_site_webhook_instead_of_the_global_one(): void
    {
        Http::fake(['hooks.slack.com/*' => Http::response('ok')]);
        AlertWebhook::save(self::GLOBAL);
        $site = $this->site(['alert_webhook' => self::OWN, 'alert_webhook_mode' => 'instead']);
        $other = Site::create(['name' => 'Blog', 'origin' => 'https://blog.example']);

        Uptime::tell($site, 'Shop is down', 'x');
        Uptime::tell($other, 'Blog is down', 'x');

        // Shop only to its own; a site without one still follows the install-wide webhook.
        $this->assertSame([self::OWN, self::GLOBAL], $this->posted());
        $this->assertSame([self::OWN], AlertWebhook::urlsFor($site));
    }

    public function test_site_webhook_alone_when_there_is_no_global_one(): void
    {
        Http::fake(['hooks.slack.com/*' => Http::response('ok')]);
        $site = $this->site(['alert_webhook' => self::OWN]);

        Uptime::tell($site, 'Shop is down', 'x');

        $this->assertSame([self::OWN], $this->posted());
    }

    public function test_regression_alerts_follow_the_site_webhook(): void
    {
        Http::fake(['hooks.slack.com/*' => Http::response('ok')]);
        AlertWebhook::save(self::GLOBAL);
        $site = $this->site(['alert_webhook' => self::OWN, 'alert_webhook_mode' => 'instead']);
        $this->views($site, 700, 8 * 24, 24, 2000);
        $this->views($site, 200, 24, 0, 3600);

        $this->artisan('perf:regressions')->assertSuccessful();

        $this->assertSame([self::OWN], $this->posted());
    }

    public function test_saving_the_site_webhook(): void
    {
        Http::fake(['hooks.slack.com/*' => Http::response('ok')]);
        $site = $this->site();
        $admin = $this->admin();

        $this->actingAs($admin)->put(route('site.webhook', $site), ['url' => 'http://hooks.slack.com/x', 'mode' => 'also'])->assertSessionHasErrors('url');
        $this->actingAs($admin)->put(route('site.webhook', $site), ['mode' => 'also'])->assertSessionHasErrors('url');
        $this->assertNull($site->fresh()->alert_webhook);

        $this->actingAs($admin)->put(route('site.webhook', $site), ['url' => self::OWN, 'mode' => 'instead'])->assertSessionHasNoErrors();
        $this->assertSame([self::OWN], $this->posted()); // the hello
        $site->refresh();
        $this->assertSame(self::OWN, $site->alert_webhook);
        $this->assertSame('instead', $site->alert_webhook_mode);
        $this->assertNotSame(self::OWN, \DB::table('sites')->where('id', $site->id)->value('alert_webhook')); // encrypted at rest

        // The page tells whether one is saved but never the URL.
        $this->actingAs($admin)->get(route('site.settings', $site))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('webhook.masked', 'hooks.slack.com/…eown')->where('webhook.mode', 'instead'))
            ->assertDontSee('siteown', false);

        // Mode alone can change without pasting the address again.
        $this->actingAs($admin)->put(route('site.webhook', $site), ['mode' => 'also'])->assertSessionHasNoErrors();
        $this->assertSame('also', $site->fresh()->alert_webhook_mode);

        $this->actingAs($admin)->post(route('site.webhook.test', $site))->assertSessionHas('status', 'Test message posted.');
        $this->assertCount(2, $this->posted());

        $this->actingAs($admin)->put(route('site.webhook', $site), ['remove' => 1]);
        $this->assertNull($site->fresh()->alert_webhook);

        $this->actingAs($this->viewer())->put(route('site.webhook', $site), ['url' => self::OWN, 'mode' => 'also'])->assertForbidden();
    }

    public function test_site_webhook_is_checked_like_the_global_one(): void
    {
        Http::fake();
        AlertWebhook::$resolver = fn () => ['10.0.0.5'];
        $site = $this->site();

        $this->actingAs($this->admin())->put(route('site.webhook', $site), ['url' => 'https://internal.example/hook', 'mode' => 'also'])
            ->assertSessionHasErrors('url');
        $this->assertNull($site->fresh()->alert_webhook);
    }

    // ----- Budgets ----------------------------------------------------------

    /** One lab run of /shoes on mobile, $minsAgo minutes ago, with $js bytes of JavaScript. */
    private function labRun(Site $site, int $minsAgo, int $js): void
    {
        $types = json_encode(['html' => 50000, 'js' => $js, 'css' => 40000, 'img' => 100000, 'font' => 0, 'media' => 0, 'other' => 0]);
        self::clickhouse("INSERT INTO lab_runs (site_id, run_at, url, path, device, runs, score, lcp, tbt, page_bytes, requests, weight_by_type, lcp_element, opportunities, error, source) VALUES
            ({$site->id}, now() - INTERVAL $minsAgo MINUTE, 'https://shop.example/shoes', '/shoes', 'mobile', 1, 80, 2000, 100, 400000, 20, '$types', '', '', '', 'local')");
    }

    public function test_budget_miss_alerts_once_and_again_on_recovery(): void
    {
        $this->mailOn();
        Http::fake(['hooks.slack.com/*' => Http::response('ok')]);
        $site = $this->site(['alert_webhook' => self::OWN, 'alert_webhook_mode' => 'instead',
            'lab_budgets' => [['path' => '*', 'device' => '*', 'metric' => 'js', 'value' => 200]]]);
        $this->labRun($site, 120, 300 * 1024); // over: 300 KB against 200

        foreach (range(1, 3) as $_) {
            $this->artisan('perf:notices')->assertSuccessful();
        }
        $this->assertSame(['Shop: lab budget missed'], $this->subjects());
        $this->assertCount(1, $this->posted());
        $this->assertStringContainsString('/shoes on mobile is over budget: JavaScript 300 KB, limit 200 KB', $this->postedTexts()[0]);
        $this->assertSame(self::OWN, $this->posted()[0]);
        $this->assertSame(1, AlertState::where('kind', 'lab_budget')->count());

        // A newer test within budget: one recovery message, then quiet.
        $this->labRun($site, 10, 150 * 1024);
        foreach (range(1, 2) as $_) {
            $this->artisan('perf:notices')->assertSuccessful();
        }
        $this->assertSame(['Shop: lab budget missed', 'Shop: lab budget met again'], $this->subjects());
        $this->assertCount(2, $this->posted());
        $this->assertSame(0, AlertState::count());

        // Over again later: alerts again.
        $this->labRun($site, 1, 400 * 1024);
        $this->artisan('perf:notices')->assertSuccessful();
        $this->assertCount(3, $this->subjects());
    }

    public function test_budgets_missed_together_are_one_message_and_respect_alert_sites(): void
    {
        $this->mailOn();
        $other = $this->site(['name' => 'Blog', 'origin' => 'https://blog.example']);
        User::where('email', 'al@example.test')->update(['alert_sites' => [$other->id]]);
        Http::fake(['hooks.slack.com/*' => Http::response('ok')]);
        $site = $this->site(['lab_budgets' => [
            ['path' => '*', 'device' => '*', 'metric' => 'js', 'value' => 200],
            ['path' => '*', 'device' => '*', 'metric' => 'img', 'value' => 50],
        ]]);
        $this->labRun($site, 60, 300 * 1024);

        $this->artisan('perf:notices')->assertSuccessful();

        $this->assertSame(2, AlertState::count());
        $this->assertSame([], $this->subjects()); // Al only wants Blog
        $this->assertSame([], $this->posted());   // and no webhook is set up

        User::where('email', 'al@example.test')->update(['alert_sites' => null]);
        $site->update(['lab_budgets' => $site->lab_budgets + [2 => ['path' => '*', 'device' => '*', 'metric' => 'css', 'value' => 10]]]);
        $this->artisan('perf:notices')->assertSuccessful();
        $this->assertSame(['Shop: lab budget missed'], $this->subjects()); // only the new one (css), not the two already known
    }

    // ----- Targets ----------------------------------------------------------

    private function views(Site $site, int $n, int $fromAgo, int $toAgo, float $lcp): void
    {
        $span = ($fromAgo - $toAgo) * 3600;
        self::clickhouse("
            INSERT INTO pageviews (site_id, pv_id, started_at, received_at, url, path, sample_rate, lcp, inp, cls)
            SELECT {$site->id}, concat('m-', toString(number), '-{$fromAgo}-{$lcp}'),
                   now() - INTERVAL {$fromAgo} HOUR + INTERVAL intDiv(number * {$span}, {$n}) SECOND, now(),
                   'https://shop.example/', '/', 1, {$lcp}, 100, 0.01
            FROM numbers({$n})
        ");
    }

    public function test_target_miss_alerts_once_and_recovers(): void
    {
        $this->mailOn();
        Http::fake(['hooks.slack.com/*' => Http::response('ok')]);
        AlertWebhook::save(self::GLOBAL);
        $site = $this->site(['targets' => [['type' => '*', 'metric' => 'lcp', 'value' => 2500]]]);

        // Too little data to say: nothing.
        $this->views($site, 10, 30, 20, 4000);
        $this->artisan('perf:notices')->assertSuccessful();
        $this->assertSame([], $this->subjects());

        $this->views($site, 200, 30, 20, 4000);
        foreach (range(1, 3) as $_) {
            $this->artisan('perf:notices')->assertSuccessful();
        }
        $this->assertSame(['Shop: target missed'], $this->subjects());
        $this->assertCount(1, $this->posted());
        $this->assertStringContainsString('Whole site: LCP is over its 2.50 s target', $this->postedTexts()[0]);

        // Lots of fast views since: p75 is back under.
        $this->views($site, 1500, 10, 1, 1200);
        $this->artisan('perf:notices')->assertSuccessful();
        $this->artisan('perf:notices')->assertSuccessful();
        $this->assertSame(['Shop: target missed', 'Shop: target met again'], $this->subjects());
        $this->assertCount(2, $this->posted());
        $this->assertSame(0, AlertState::count());
    }

    public function test_removing_a_missed_target_clears_its_state(): void
    {
        Http::fake(['hooks.slack.com/*' => Http::response('ok')]);
        $site = $this->site(['targets' => [['type' => '*', 'metric' => 'lcp', 'value' => 2500]]]);
        $this->views($site, 200, 30, 20, 4000);
        $this->artisan('perf:notices')->assertSuccessful();
        $this->assertSame(1, AlertState::count());

        $site->update(['targets' => []]);
        $this->artisan('perf:notices')->assertSuccessful();
        $this->assertSame(0, AlertState::count());
    }
}
