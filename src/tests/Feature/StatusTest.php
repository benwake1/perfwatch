<?php

namespace Tests\Feature;

use App\Console\Commands\HealthAlert;
use App\Support\AlertWebhook;
use App\Support\Heartbeat;
use App\Support\SystemStatus;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** The admin status page, its fix-it buttons, and the outage email. */
class StatusTest extends TestCase
{
    /** Redis as a healthy install sees it: recently flushed, every job beating. */
    private function healthyRedis(): void
    {
        Redis::shouldReceive('get')->andReturn((string) time());
        Redis::shouldReceive('llen')->andReturn(0);
        Redis::shouldReceive('ping')->andReturn(true);
        Redis::shouldReceive('mget')->andReturnUsing(fn (array $keys) => array_fill(0, count($keys), (string) time()));
    }

    private static function check(string $key, string $level): array
    {
        return ['key' => $key, 'label' => ucfirst($key), 'level' => $level, 'summary' => "$key is $level", 'help' => null];
    }

    public function test_admins_see_every_check(): void
    {
        $this->healthyRedis();
        $this->actingAs($this->admin())->get(route('status'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Status')
                ->where('status.checks', fn ($checks) => collect($checks)->pluck('key')->intersect(
                    ['ingest', 'redis', 'clickhouse', 'database', 'worker', 'job-lab', 'job-psi', 'job-crux', 'job-digest', 'job-regressions', 'backup', 'disk', 'mail']
                )->count() === 13)
                ->where('status.checks.0.spark', fn ($s) => count($s) === 60)
                ->etc());
    }

    public function test_healthy_services_report_ok(): void
    {
        $this->healthyRedis();
        $checks = collect(SystemStatus::check()['checks'])->keyBy('key');
        foreach (['ingest', 'redis', 'clickhouse', 'database', 'worker'] as $key) {
            $this->assertSame('ok', $checks[$key]['level'], "$key: {$checks[$key]['summary']}");
        }
        // No sites, nobody signed up for the digest: those jobs aren't needed.
        $this->assertSame('off', $checks['job-lab']['level']);
        $this->assertSame('Not in use', $checks['job-digest']['summary']);
    }

    public function test_a_failing_check_is_down_not_an_error_page(): void
    {
        Redis::shouldReceive('get')->andThrow(new \RuntimeException('Connection refused'));
        Redis::shouldReceive('llen')->andThrow(new \RuntimeException('Connection refused'));
        Redis::shouldReceive('ping')->andThrow(new \RuntimeException('Connection refused'));
        Redis::shouldReceive('mget')->andThrow(new \RuntimeException('Connection refused'));

        $s = SystemStatus::check();
        $this->assertSame('down', $s['level']);
        $this->assertSame('down', collect($s['checks'])->firstWhere('key', 'redis')['level']);
    }

    public function test_a_late_job_and_a_silent_worker(): void
    {
        $now = time();
        Redis::shouldReceive('get')->andReturn((string) $now);
        Redis::shouldReceive('llen')->andReturn(3);
        Redis::shouldReceive('ping')->andReturn(true);
        Redis::shouldReceive('mget')->andReturnUsing(fn (array $keys) => array_map(
            fn ($k) => (string) ($now - ($k === Heartbeat::PREFIX.'lab' ? 3 * 3600 : 2 * SystemStatus::WORKER_STALE)), $keys));
        $this->demoSite(10);

        $checks = collect(SystemStatus::check($now)['checks'])->keyBy('key');
        $this->assertSame('warn', $checks['job-lab']['level']);
        $this->assertStringContainsString('3 h ago', $checks['job-lab']['summary']);
        $this->assertSame('down', $checks['worker']['level']);
        $this->assertStringContainsString('3 tests queued', $checks['worker']['summary']);
    }

    public function test_worker_row_explains_the_cpu_calibration(): void
    {
        Redis::shouldReceive('get')->with('perf:lab:calibration')->andReturn(json_encode(['index' => 312.5, 'multiplier' => 1, 'fixed' => false, 'target' => 450]));
        $this->healthyRedis();

        $help = collect(SystemStatus::check()['checks'])->firstWhere('key', 'worker')['help'];
        $this->assertStringContainsString('scores 313 on Lighthouse’s CPU benchmark', $help);
        $this->assertStringContainsString('slow it 1× instead of Lighthouse’s usual 4×', $help);
        $this->assertStringContainsString('Desktop tests can’t be sped up', $help);
    }

    public function test_viewers_cant_see_status(): void
    {
        $viewer = $this->viewer();
        $this->actingAs($viewer)->get(route('status'))->assertForbidden();
        $this->actingAs($viewer)->post(route('status.flush'))->assertForbidden();
        $this->actingAs($viewer)->get(route('sites'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('health', null)->etc());
    }

    public function test_admin_pages_share_the_overall_level(): void
    {
        $this->healthyRedis();
        $this->actingAs($this->admin())->get(route('sites'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('health.url', '/status')
                ->where('health.level', fn ($l) => in_array($l, ['ok', 'warn'], true))->etc());
    }

    public function test_flush_now(): void
    {
        Redis::shouldReceive('lrange')->andReturn([]);
        Redis::shouldReceive('set');
        $this->actingAs($this->admin())->from(route('status'))->post(route('status.flush'))
            ->assertRedirect(route('status'))->assertSessionHas('status');
    }

    public function test_clear_stuck_locks(): void
    {
        $this->actingAs($this->admin())->from(route('status'))->post(route('status.locks'))
            ->assertRedirect(route('status'))->assertSessionHas('status');
    }

    public function test_test_page_view_goes_through_the_beacon_endpoint(): void
    {
        config(['perf.test_beacon_wait' => 0]);
        $site = $this->demoSite(10);
        Redis::shouldReceive('rpush')->once()->withArgs(fn ($queue, $row) => $queue === config('perf.beacon_queue')
            && str_contains($row, '"site_id":'.$site->id) && str_contains($row, '__perfwatch-test'));

        // Nothing flushes in a test, so it never arrives: the page says data isn't flowing.
        $this->actingAs($this->admin())->from(route('status'))->post(route('status.beacon'))
            ->assertRedirect(route('status'))->assertSessionHasErrors('status');
    }

    public function test_test_page_view_needs_a_site(): void
    {
        $this->actingAs($this->admin())->from(route('status'))->post(route('status.beacon'))
            ->assertSessionHasErrors(['status' => 'Add a site first: a test page view has to belong to one.']);
    }

    public function test_heartbeats_read_missing_as_null(): void
    {
        Redis::shouldReceive('mget')->with([Heartbeat::PREFIX.'a', Heartbeat::PREFIX.'b'])->andReturn(['123', null]);
        $this->assertSame(['a' => 123, 'b' => null], Heartbeat::get(['a', 'b']));
    }

    public function test_worst_level_wins(): void
    {
        $this->assertSame('ok', SystemStatus::worst(['ok', 'off']));
        $this->assertSame('warn', SystemStatus::worst(['ok', 'warn', 'off']));
        $this->assertSame('down', SystemStatus::worst(['warn', 'down', 'ok']));
    }

    // ----- Outage email ---------------------------------------------------

    public function test_alert_waits_out_a_short_blip(): void
    {
        $now = 1_000_000;
        $down = [self::check('ingest', 'down'), self::check('redis', 'ok')];

        $first = HealthAlert::decide($down, null, $now);
        $this->assertNull($first['mail']);
        $this->assertSame(['ingest'], $first['state']['keys']);

        $later = HealthAlert::decide($down, $first['state'], $now + 60);
        $this->assertNull($later['mail']);

        // Back before the grace period ran out: no email either way.
        $this->assertSame(['state' => null, 'mail' => null], HealthAlert::decide([self::check('ingest', 'ok')], $later['state'], $now + 120));
    }

    public function test_alert_after_the_grace_period_then_every_few_hours(): void
    {
        $now = 1_000_000;
        $down = [self::check('ingest', 'down'), self::check('disk', 'warn')];
        $state = HealthAlert::decide($down, null, $now)['state'];

        $due = HealthAlert::decide($down, $state, $now + HealthAlert::GRACE_MINUTES * 60);
        [$subject, $body] = $due['mail'];
        $this->assertSame('PerfWatch problem: Ingest', $subject);
        $this->assertStringContainsString('ingest is down', $body);
        $this->assertStringNotContainsString('disk', $body, 'Warnings don’t email');

        $sent = ['sent' => true, 'sentAt' => $now + 180] + $due['state'];
        $this->assertNull(HealthAlert::decide($down, $sent, $now + 3600)['mail']);
        $this->assertNotNull(HealthAlert::decide($down, $sent, $now + 180 + HealthAlert::REPEAT_HOURS * 3600)['mail']);
    }

    public function test_alert_again_when_another_check_goes_down(): void
    {
        $now = 1_000_000;
        $sent = ['keys' => ['ingest'], 'since' => $now, 'sent' => true, 'sentAt' => $now + 180];
        $more = HealthAlert::decide([self::check('ingest', 'down'), self::check('worker', 'down')], $sent, $now + 600);
        $this->assertSame('PerfWatch problems: 2 checks down', $more['mail'][0]);
    }

    public function test_recovery_email_only_after_an_alert(): void
    {
        $ok = [self::check('ingest', 'ok')];
        $this->assertSame('PerfWatch is collecting data again',
            HealthAlert::decide($ok, ['keys' => ['ingest'], 'since' => 1, 'sent' => true, 'sentAt' => 2], 1_000)['mail'][0]);
        $this->assertNull(HealthAlert::decide($ok, null, 1_000)['mail']);
    }

    public function test_alert_command_emails_admins(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'array']]);
        Redis::shouldReceive('get')->andReturn((string) (time() - 3600));
        Redis::shouldReceive('llen')->andReturn(500);
        Redis::shouldReceive('ping')->andReturn(true);
        Redis::shouldReceive('mget')->andReturnUsing(fn (array $keys) => array_fill(0, count($keys), null));
        $this->admin();
        cache()->forever(HealthAlert::STATE, ['keys' => ['ingest'], 'since' => time() - 600, 'sent' => false, 'sentAt' => null]);

        $this->artisan('perf:health-alert')->assertSuccessful();

        $sent = app('mailer')->getSymfonyTransport()->messages();
        $this->assertCount(1, $sent);
        $this->assertSame('PerfWatch problem: Page views from visitors', $sent[0]->getOriginalMessage()->getSubject());
        $this->assertTrue(cache()->get(HealthAlert::STATE)['sent']);
    }

    public function test_outage_goes_to_the_webhook_without_email(): void
    {
        Http::fake(['hooks.slack.com/*' => Http::response('ok')]);
        AlertWebhook::save('https://hooks.slack.com/services/T0/B0/xyz');
        Redis::shouldReceive('get')->andReturn((string) (time() - 3600));
        Redis::shouldReceive('llen')->andReturn(500);
        Redis::shouldReceive('ping')->andReturn(true);
        Redis::shouldReceive('mget')->andReturnUsing(fn (array $keys) => array_fill(0, count($keys), null));
        cache()->forever(HealthAlert::STATE, ['keys' => ['ingest'], 'since' => time() - 600, 'sent' => false, 'sentAt' => null]);

        $this->artisan('perf:health-alert')->assertSuccessful();

        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'hooks.slack.com')
            && str_starts_with($r['text'], '*PerfWatch problem: Page views from visitors*'));
        $this->assertTrue(cache()->get(HealthAlert::STATE)['sent']);
    }
}
