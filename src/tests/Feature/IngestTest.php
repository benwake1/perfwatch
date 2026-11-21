<?php

namespace Tests\Feature;

use App\Support\Ingest;
use Illuminate\Support\Facades\Redis;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Telling people when page views stop arriving, instead of letting the numbers quietly freeze. */
class IngestTest extends TestCase
{
    private function redis(?int $lastFlush, int $queued): void
    {
        Redis::shouldReceive('get')->with(Ingest::LAST_FLUSH_KEY)->andReturn($lastFlush === null ? null : (string) $lastFlush);
        Redis::shouldReceive('llen')->with(config('perf.beacon_queue'))->andReturn($queued);
    }

    public function test_recent_flush_is_ok(): void
    {
        $this->redis(1_000_000 - 30, 4);
        $s = Ingest::status(1_000_000);
        $this->assertTrue($s['ok']);
        $this->assertNull($s['problem']);
        $this->assertSame(30, $s['secondsSince']);
    }

    public function test_fresh_install_with_nothing_queued_is_ok(): void
    {
        $this->redis(null, 0);
        $this->assertTrue(Ingest::status()['ok']);
    }

    public function test_stale_flush_is_a_problem(): void
    {
        $this->redis(1_000_000 - 3 * 3600, 812);
        $s = Ingest::status(1_000_000);
        $this->assertFalse($s['ok']);
        $this->assertStringContainsString('3 hours', $s['problem']);
        $this->assertStringContainsString('812 are waiting', $s['problem']);
    }

    public function test_never_flushed_with_a_queue_is_a_problem(): void
    {
        $this->redis(null, 5);
        $this->assertStringContainsString('scheduler', Ingest::status()['problem']);
    }

    public function test_health_endpoint_reports_a_stall(): void
    {
        $this->redis(time() - 600, 50);
        $this->getJson('/health')->assertStatus(503)->assertJsonPath('ok', false)->assertJsonPath('ingest.queued', 50);
    }

    public function test_health_endpoint_ok(): void
    {
        $this->redis(time() - 5, 0);
        $this->getJson('/health')->assertOk()->assertJsonPath('ok', true);
    }

    public function test_flush_records_its_last_success(): void
    {
        Redis::shouldReceive('lrange')->andReturn([]);
        Redis::shouldReceive('set')->once()->withArgs(fn ($key, $value) => $key === Ingest::LAST_FLUSH_KEY && abs($value - time()) < 5);
        $this->artisan('perf:flush')->assertSuccessful();
    }

    public function test_signed_in_pages_get_the_ingest_status(): void
    {
        $this->redis(time() - 900, 3);
        $this->actingAs($this->admin())->get(route('sites'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('ingest.ok', false)->etc());
    }

    public function test_site_silence_needs_a_usual_rate_and_an_hour_of_quiet(): void
    {
        $now = 10_000_000;
        // 7 * 24 * 10 = 1680 views a week is 10 an hour: two quiet hours means about 20 missing.
        $s = Ingest::silence(1680, $now - 7200, $now);
        $this->assertSame(20, $s['expected']);
        $this->assertSame(2.0, $s['hours']);

        $this->assertNull(Ingest::silence(1680, $now - 1800, $now), 'under an hour is normal');
        $this->assertNull(Ingest::silence(20, $now - 86400, $now), 'a quiet site going quiet is not news');
        $this->assertNull(Ingest::silence(0, 0, $now), 'no data at all is the install page’s job');
    }

    public function test_site_pages_get_silence_for_a_quiet_site(): void
    {
        $site = $this->demoSite();
        $this->actingAs($this->viewer())->get(route('site', $site))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('silence')->etc());
    }
}
