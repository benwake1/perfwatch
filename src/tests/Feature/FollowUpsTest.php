<?php

namespace Tests\Feature;

use App\Mcp\PerfWatchServer;
use App\Mcp\Tools\LabResults;
use App\Mcp\Tools\MonthlyReport;
use App\Mcp\Tools\UptimeStatus;
use App\Models\Site;
use App\Models\User;
use App\Support\AlertWebhook;
use App\Support\Certificate;
use App\Support\Report;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use App\Support\ReportMail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Certificate warnings, uptime for assistants and the report, scheduled reports and webhook addresses. */
class FollowUpsTest extends TestCase
{
    private function shop(array $extra = []): Site
    {
        return Site::create($extra + ['name' => 'Shop', 'origin' => 'https://shop.example', 'uptime_enabled' => true]);
    }

    private function mailToArray(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'array']]);
    }

    private function subjects(): array
    {
        return array_map(fn ($m) => $m->getOriginalMessage()->getSubject(), app('mailer')->getSymfonyTransport()->messages()->all());
    }

    // ----- Certificates -----------------------------------------------------

    public function test_certificate_warnings_at_14_and_3_days_and_on_expiry_once_each(): void
    {
        $this->mailToArray();
        User::create(['name' => 'Al', 'email' => 'al@example.test', 'password' => 'secret-password', 'role' => 'viewer', 'alerts' => true]);
        $site = $this->shop();
        $expires = now()->addDays(40);
        $reads = [];
        Certificate::$reader = function (string $host) use (&$expires, &$reads) {
            $reads[] = $host;

            return ['expires' => $expires->copy(), 'issuer' => "Let's Encrypt"];
        };
        Http::fake(['shop.example/*' => Http::response('ok')]);
        $run = function (Carbon $at) {
            Carbon::setTestNow($at);
            $this->artisan('perf:uptime')->assertSuccessful();
        };
        $t = now()->copy();

        $run($t);
        $this->assertSame(['shop.example'], $reads);
        $this->assertSame([], $this->subjects());
        $run($t->copy()->addHours(2)); // read every 6 hours, not every minute
        $this->assertCount(1, $reads);

        $run($t->copy()->addDays(27)); // 13 days left
        $run($t->copy()->addDays(28)); // still within 14: no repeat
        $run($t->copy()->addDays(38)); // 2 days left
        $run($t->copy()->addDays(41)); // expired
        $this->assertSame(['Shop: HTTPS certificate expires in 13 days', 'Shop: HTTPS certificate expires in 2 days',
            'Shop: HTTPS certificate has expired'], $this->subjects());
        $this->assertSame(0, $site->fresh()->cert_alerted);

        // Renewed: the warnings start over.
        $expires = $t->copy()->addDays(131);
        $run($t->copy()->addDays(42));
        $this->assertNull($site->fresh()->cert_alerted);
        $this->assertSame("Let's Encrypt", $site->fresh()->cert_issuer);
        $this->assertCount(3, $this->subjects());
        Carbon::setTestNow();
    }

    public function test_certificates_are_only_read_for_https_sites_with_uptime_on(): void
    {
        $reads = [];
        Certificate::$reader = function (string $host) use (&$reads) {
            $reads[] = $host;

            return null;
        };
        $this->shop(['name' => 'Plain', 'origin' => 'http://plain.example']);
        Site::create(['name' => 'Off', 'origin' => 'https://off.example']);
        Http::fake(['*' => Http::response('ok')]);

        $this->artisan('perf:uptime')->assertSuccessful();
        $this->assertSame([], $reads);
    }

    public function test_the_uptime_page_shows_the_certificate(): void
    {
        $site = $this->shop(['cert_expires_at' => now()->addDays(10)->addHour(), 'cert_issuer' => 'Sectigo']);
        $this->actingAs($this->viewer())->get(route('site.uptime', $site))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('cert.days', 10)->where('cert.issuer', 'Sectigo')->etc());
    }

    // ----- Uptime for assistants and the report -----------------------------

    /** Checks every 5 minutes from $from for $n checks; $down lists the indexes that failed. */
    private function checks(Site $site, int $from, int $n, array $down = []): void
    {
        $rows = [];
        for ($i = 0; $i < $n; $i++) {
            $bad = in_array($i, $down, true);
            $rows[] = sprintf("(%d, '%s', %d, %d, %d, '%s')", $site->id, gmdate('Y-m-d H:i:s', $from + $i * 300), $bad ? 0 : 1, $bad ? 503 : 200, $bad ? 0 : 200, $bad ? 'HTTP 503' : '');
        }
        self::clickhouse('INSERT INTO uptime_checks (site_id, checked_at, ok, status, ms, error) VALUES '.implode(',', $rows));
    }

    public function test_assistants_can_ask_about_uptime(): void
    {
        $site = $this->shop(['uptime_state' => 'up', 'uptime_changed_at' => now()->subHours(3), 'uptime_checked_at' => now(),
            'cert_expires_at' => now()->addDays(60)->addHour(), 'cert_issuer' => 'Sectigo']);
        $this->checks($site, time() - 100 * 300, 100, [50, 51, 52]);
        $other = Site::create(['name' => 'Other', 'origin' => 'https://other.example']);
        $user = User::create(['name' => 'C', 'email' => 'c@example.test', 'password' => 'secret-password', 'role' => 'viewer', 'all_sites' => false]);
        $user->sites()->sync([$site->id]);
        $user = $user->withAccessToken($user->createToken('t', ['mcp:read'])->accessToken);

        $res = PerfWatchServer::actingAs($user)->tool(UptimeStatus::class, ['site' => $site->id])->assertOk()->assertSee('Shop is up');
        $data = (fn () => $this->response->toArray())->call($res)['result']['structuredContent'];
        $this->assertSame(97.0, (float) $data['availability_pct']['24h']);
        $this->assertCount(1, $data['outages_30d']);
        $this->assertSame(3, $data['outages_30d'][0]['failed_checks']);
        $this->assertSame(60, $data['certificate']['days_left']);
        $this->assertStringEndsWith("/sites/{$site->getRouteKey()}/uptime", $data['dashboard_url']);

        PerfWatchServer::actingAs($user)->tool(UptimeStatus::class, ['site' => $other->id])->assertHasErrors(['No site with that id']);
    }

    public function test_the_client_report_mentions_availability_when_there_were_checks(): void
    {
        $site = $this->shop();
        $month = gmdate('Y-m', strtotime('first day of last month'));
        $start = strtotime("$month-01 00:00:00 UTC");
        $this->assertNull(Report::build($site, $month)['uptime']);

        $this->checks($site, $start + 86400, 200, [10, 11, 12, 13]); // one 20-minute outage
        $r = Report::build($site, $month);
        $this->assertSame(1, $r['uptime']['outages']);
        $this->assertSame(98.0, (float) $r['uptime']['availability']);
        $texts = array_column($r['highlights'], 'text');
        $this->assertContains('The site answered 98.0% of uptime checks: one outage, 20 minutes.', $texts);
        $this->assertLessThanOrEqual(6, count($texts));
    }

    // ----- Scheduled reports ------------------------------------------------

    /** Redis as an array, so the test can play the lab worker. */
    private function fakeRedis(): object
    {
        $fake = new class
        {
            public array $kv = [];

            public array $queue = [];

            public function get($k)
            {
                return $this->kv[$k] ?? null;
            }

            public function setex($k, $ttl, $v)
            {
                $this->kv[$k] = $v;
            }

            public function del($keys)
            {
                foreach ((array) $keys as $k) {
                    unset($this->kv[$k]);
                }
            }

            public function rpush($q, $v)
            {
                $this->queue[] = json_decode($v, true);
            }
        };
        Redis::swap($fake);

        return $fake;
    }

    private function run_at(string $at): void
    {
        Carbon::setTestNow(Carbon::parse($at, 'UTC'));
        $this->artisan('perf:send-reports')->assertSuccessful();
    }

    public function test_the_monthly_report_is_queued_once_on_the_1st_and_emailed_when_printed(): void
    {
        $this->mailToArray();
        $redis = $this->fakeRedis();
        $site = $this->shop(['report_recipients' => ['a@client.example', 'b@client.example'], 'report_sent_month' => '2026-10']);

        $this->run_at('2026-11-30 12:00');
        $this->run_at('2026-12-01 06:55'); // too early on the 1st
        $this->assertCount(0, $redis->queue);

        $this->run_at('2026-12-01 07:00');
        $this->run_at('2026-12-01 07:05'); // still printing: not queued again
        $this->assertCount(1, $redis->queue);
        $this->assertStringContainsString('month=2026-11', $redis->queue[0]['path']);

        $redis->kv["perf:pdf:{$redis->queue[0]['id']}:data"] = base64_encode('%PDF-1.4 fake');
        $this->run_at('2026-12-01 07:10');
        $sent = app('mailer')->getSymfonyTransport()->messages()->all();
        $this->assertCount(2, $sent);
        $msg = $sent[0]->getOriginalMessage();
        $this->assertSame('Shop: website performance report, November 2026', $msg->getSubject());
        $this->assertSame('a@client.example', $msg->getTo()[0]->getAddress());
        $this->assertSame('shop-performance-2026-11.pdf', $msg->getAttachments()[0]->getFilename());
        $this->assertSame('2026-11', $site->fresh()->report_sent_month);

        $this->run_at('2026-12-01 07:15');
        $this->run_at('2026-12-15 07:15');
        $this->assertCount(1, $redis->queue);
        $this->assertCount(2, app('mailer')->getSymfonyTransport()->messages()->all());
        Carbon::setTestNow();
    }

    public function test_a_report_that_fails_to_print_is_retried_then_given_up_on(): void
    {
        $this->mailToArray();
        $redis = $this->fakeRedis();
        $site = $this->shop(['report_recipients' => ['a@client.example'], 'report_sent_month' => '2026-10']);

        $this->run_at('2026-12-01 08:00');
        for ($i = 0; $i < ReportMail::TRIES; $i++) {
            $redis->kv['perf:pdf:'.end($redis->queue)['id'].':error'] = 'Timed out';
            $this->run_at('2026-12-01 08:0'.($i + 1));
        }
        $this->assertCount(ReportMail::TRIES, $redis->queue);
        $this->assertNull(ReportMail::pending($site));
        $this->assertStringContainsString("The 2026-11 report wasn't sent: Timed out", ReportMail::lastError($site));
        $this->assertSame('2026-11', $site->fresh()->report_sent_month);
        $this->assertCount(0, app('mailer')->getSymfonyTransport()->messages()->all());

        $this->run_at('2026-12-02 08:00'); // not tried again this month
        $this->assertCount(ReportMail::TRIES, $redis->queue);
        Carbon::setTestNow();
    }

    public function test_nothing_is_sent_while_email_is_not_set_up(): void
    {
        $redis = $this->fakeRedis();
        $this->shop(['report_recipients' => ['a@client.example']]);
        $this->run_at('2026-12-01 08:00');
        $this->assertCount(0, $redis->queue);
        Carbon::setTestNow();
    }

    public function test_admins_set_the_recipients_and_the_first_email_is_next_month(): void
    {
        $this->fakeRedis();
        Carbon::setTestNow(Carbon::parse('2026-11-20 10:00', 'UTC'));
        $site = $this->shop();
        $admin = User::create(['name' => 'Ad', 'email' => 'ad@example.test', 'password' => 'secret-password', 'role' => 'admin']);

        $this->actingAs($admin)->put(route('report.schedule', $site), ['recipients' => "a@client.example\nnot an email"])
            ->assertSessionHasErrors('list.1');
        $this->actingAs($admin)->put(route('report.schedule', $site), ['recipients' => implode(',', array_map(fn ($i) => "p$i@client.example", range(1, 11)))])
            ->assertSessionHasErrors('list');

        $this->actingAs($admin)->put(route('report.schedule', $site), ['recipients' => " a@client.example,\nb@client.example\na@client.example "])
            ->assertSessionHasNoErrors();
        $site->refresh();
        $this->assertSame(['a@client.example', 'b@client.example'], $site->report_recipients);
        $this->assertSame('2026-10', $site->report_sent_month); // October isn't sent; November's goes out on 1 December

        $this->actingAs($admin)->get(route('site.settings', $site))->assertInertia(fn (Assert $p) => $p
            ->where('reportMail.recipients', "a@client.example\nb@client.example")
            ->where('reportMail.mailReady', false));

        $this->actingAs($admin)->post(route('report.send', $site))->assertSessionHasErrors('recipients');

        $this->actingAs($admin)->put(route('report.schedule', $site), ['recipients' => ''])->assertSessionHasNoErrors();
        $this->assertNull($site->fresh()->report_recipients);

        $viewer = User::create(['name' => 'V', 'email' => 'v@example.test', 'password' => 'secret-password', 'role' => 'viewer']);
        $this->actingAs($viewer)->put(route('report.schedule', $site), ['recipients' => 'x@client.example'])->assertForbidden();
        Carbon::setTestNow();
    }

    public function test_send_now_queues_last_months_report(): void
    {
        $this->mailToArray();
        $redis = $this->fakeRedis();
        Carbon::setTestNow(Carbon::parse('2026-11-20 10:00', 'UTC'));
        $site = $this->shop(['report_recipients' => ['a@client.example'], 'report_sent_month' => '2026-10']);
        $admin = User::create(['name' => 'Ad', 'email' => 'ad@example.test', 'password' => 'secret-password', 'role' => 'admin']);

        $this->actingAs($admin)->post(route('report.send', $site))->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('report.send', $site))->assertSessionHasNoErrors(); // already preparing
        $this->assertCount(1, $redis->queue);
        $this->assertSame('2026-10', ReportMail::pending($site)['month']);
        Carbon::setTestNow();
    }

    // ----- Webhook addresses ------------------------------------------------

    public function test_webhooks_to_private_addresses_are_refused(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        AlertWebhook::$resolver = fn (string $host) => match ($host) {
            'internal.example' => ['10.0.0.5'],
            'mixed.example' => ['203.0.113.7', '127.0.0.1'],
            default => [],
        };
        $this->assertStringContainsString('private network (10.0.0.5)', AlertWebhook::send('T', 'x', 'https://internal.example/hook'));
        $this->assertStringContainsString('127.0.0.1', AlertWebhook::send('T', 'x', 'https://mixed.example/hook'));
        $this->assertStringContainsString('private network', AlertWebhook::send('T', 'x', 'https://169.254.169.254/latest'));
        $this->assertStringContainsString('private network', AlertWebhook::send('T', 'x', 'https://[::1]/hook'));
        $this->assertStringContainsString("Couldn't find the address", AlertWebhook::send('T', 'x', 'https://nowhere.example/hook'));
        Http::assertNothingSent();

        $admin = User::create(['name' => 'Ad', 'email' => 'ad@example.test', 'password' => 'secret-password', 'role' => 'admin']);
        $this->actingAs($admin)->put(route('settings.webhook'), ['url' => 'https://internal.example/hook'])->assertSessionHasErrors('url');
        $this->assertNull(AlertWebhook::url());

        config(['perf.webhook_allow_private' => true]);
        $this->assertNull(AlertWebhook::send('T', 'x', 'https://internal.example/hook'));
        Http::assertSentCount(1);
    }

    // ----- MCP additions ----------------------------------------------------

    private function mcpUser(Site $site): User
    {
        $user = User::create(['name' => 'C', 'email' => 'c@example.test', 'password' => 'secret-password', 'role' => 'viewer', 'all_sites' => false]);
        $user->sites()->sync([$site->id]);

        return $user->withAccessToken($user->createToken('t', ['mcp:read'])->accessToken);
    }

    private function structured($res): array
    {
        return (fn () => $this->response->toArray())->call($res)['result']['structuredContent'];
    }

    public function test_assistants_get_the_monthly_report(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-20 10:00', 'UTC'));
        $site = $this->shop(['created_at' => now()->subMonths(3)]);
        $this->checks($site, Carbon::parse('2026-10-10 00:00', 'UTC')->getTimestamp(), 100, [50, 51]);
        $other = Site::create(['name' => 'Other', 'origin' => 'https://other.example']);
        $user = $this->mcpUser($site);

        $res = PerfWatchServer::actingAs($user)->tool(MonthlyReport::class, ['site' => $site->id])->assertOk()->assertSee('Shop, October 2026');
        $data = $this->structured($res);
        $this->assertSame('2026-10', $data['month']);
        $this->assertSame(98.0, (float) $data['uptime']['availability_pct']);
        $this->assertSame(1, $data['uptime']['outages']);
        $this->assertContains('The site answered 98.0% of uptime checks: one outage, 10 minutes.', $data['highlights']);
        $this->assertArrayHasKey('lcp', $data['metrics']);
        $this->assertStringEndsWith("/sites/{$site->getRouteKey()}/report?month=2026-10", $data['dashboard_url']);

        $this->assertSame('2026-11', $this->structured(PerfWatchServer::actingAs($user)->tool(MonthlyReport::class, ['site' => $site->id, 'month' => '2026-11']))['month']);
        PerfWatchServer::actingAs($user)->tool(MonthlyReport::class, ['site' => $site->id, 'month' => '2019-01'])->assertHasErrors(['Pick a month']);
        PerfWatchServer::actingAs($user)->tool(MonthlyReport::class, ['site' => $other->id])->assertHasErrors(['No site with that id']);
        Carbon::setTestNow();
    }

    public function test_the_mcp_server_explains_navigation_types(): void
    {
        $this->assertStringContainsString('soft-navigation', PerfWatchServer::instructions());
        $this->assertStringContainsString('monthly-report', PerfWatchServer::instructions());
        $this->assertStringContainsString('Lab throttling is either simulated', PerfWatchServer::instructions());
        $site = $this->shop();
        PerfWatchServer::actingAs($this->mcpUser($site))->tool(\App\Mcp\Tools\SiteOverview::class, ['site' => $site->id, 'navigation' => 'soft-navigation'])->assertOk();
    }

    public function test_lab_results_say_which_pages_were_picked_from_traffic(): void
    {
        $site = $this->shop(['lab_urls' => ['https://shop.example/'], 'lab_auto' => 1,
            'lab_auto_urls' => [['url' => 'https://shop.example/p/shoe', 'type' => 'product', 'views' => 900]]]);
        $at = gmdate('Y-m-d H:i:s', time() - 600);
        self::clickhouse("INSERT INTO lab_runs (site_id, run_at, url, path, device, runs, score, lcp, tbt, lcp_element, opportunities, error, source) VALUES
            ({$site->id}, '$at', 'https://shop.example/', '/', 'mobile', 1, 80, 2000, 100, '', '', '', 'local'),
            ({$site->id}, '$at', 'https://shop.example/p/shoe', '/p/shoe', 'mobile', 1, 81, 2000, 100, '', '', '', 'local')");
        $pages = collect($this->structured(PerfWatchServer::actingAs($this->mcpUser($site))->tool(LabResults::class, ['site' => $site->id]))['pages'])->keyBy('page');
        $this->assertSame('listed by an admin', $pages['/']['chosen']);
        $this->assertSame('picked from traffic', $pages['/p/shoe']['chosen']);
        $this->assertSame('product', $pages['/p/shoe']['picked_as_busiest_of_page_type']);
        $this->assertSame('simulated', $pages['/']['throttling']);
        $this->assertSame('simulated', $pages['/']['score_history'][0]['throttling']);
    }
}
