<?php

namespace Tests\Feature;

use App\Http\Controllers\BeaconController;
use App\Models\Site;
use App\Support\Exclude;
use Illuminate\Support\Facades\Redis;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ApiTest extends TestCase
{
    private function beacon(Site $site, array $extra = []): string
    {
        return json_encode(array_merge(['key' => $site->public_key, 'pv' => uniqid(), 'url' => 'https://shop.example/products/a', 'started' => (int) (microtime(true) * 1000), 'lcp' => 1800], $extra));
    }

    public function test_beacon_is_queued(): void
    {
        $site = Site::create(['name' => 'Shop', 'origin' => 'https://shop.example']);
        Redis::shouldReceive('rpush')->once()->withArgs(fn ($queue, $json) => $queue === config('perf.beacon_queue') && json_decode($json, true)['lcp'] == 1800);

        $this->call('POST', '/api/beacon', [], [], [], ['CONTENT_TYPE' => 'text/plain'], $this->beacon($site))->assertNoContent();
    }

    public function test_beacons_for_other_sites_or_keys_are_dropped(): void
    {
        $site = Site::create(['name' => 'Shop', 'origin' => 'https://shop.example']);
        Redis::shouldReceive('rpush')->never();

        $this->call('POST', '/api/beacon', [], [], [], [], $this->beacon($site, ['url' => 'https://other.example/']))->assertNoContent();
        $this->call('POST', '/api/beacon', [], [], [], [], json_encode(['key' => 'nope', 'pv' => 'x', 'url' => 'https://shop.example/']))->assertNoContent();
        $this->call('POST', '/api/beacon', [], [], [], [], 'not json')->assertNoContent();
    }

    public function test_beacons_from_lab_tools_are_dropped(): void
    {
        $site = Site::create(['name' => 'Shop', 'origin' => 'https://shop.example']);
        Redis::shouldReceive('rpush')->never();
        $chrome = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/136.0.0.0 Safari/537.36';

        foreach (["$chrome PerfWatch-Lab", "$chrome Chrome-Lighthouse", str_replace('Chrome/', 'HeadlessChrome/', $chrome), "$chrome PTST/250101.123"] as $ua) {
            $this->call('POST', '/api/beacon', [], [], [], ['HTTP_USER_AGENT' => $ua], $this->beacon($site))->assertNoContent();
        }
        $this->assertFalse(BeaconController::isTestBrowser($chrome));
    }

    public function test_a_sites_own_exclusions_are_dropped(): void
    {
        $site = Site::create(['name' => 'Shop', 'origin' => 'https://shop.example', 'exclude' => ['203.0.113.0/24', '2001:db8:1:2::/64', 'UptimeRobot']]);
        Redis::shouldReceive('rpush')->never();

        $this->call('POST', '/api/beacon', [], [], [], ['REMOTE_ADDR' => '162.158.0.1', 'HTTP_CF_CONNECTING_IP' => '203.0.113.77'], $this->beacon($site))->assertNoContent();
        $this->call('POST', '/api/beacon', [], [], [], ['REMOTE_ADDR' => '162.158.0.1', 'HTTP_CF_CONNECTING_IP' => '2001:db8:1:2:abcd::9'], $this->beacon($site))->assertNoContent();
        $this->call('POST', '/api/beacon', [], [], [], ['HTTP_USER_AGENT' => 'Mozilla/5.0 (compatible; uptimerobot/2.0)'], $this->beacon($site))->assertNoContent();

        // Everyone else still counts.
        Redis::shouldReceive('rpush')->once();
        $this->call('POST', '/api/beacon', [], [], [], ['REMOTE_ADDR' => '162.158.0.1', 'HTTP_CF_CONNECTING_IP' => '198.51.100.4'], $this->beacon($site))->assertNoContent();
    }

    public function test_exclusion_rules_are_checked(): void
    {
        $this->assertSame(['203.0.113.7', '10.0.0.0/8', 'Pingdom'], Exclude::parse("203.0.113.7\n\n# office\n10.0.0.0/8\nPingdom\nPingdom\n"));
        $this->assertSame('2001:db8:1:2::/64', Exclude::suggest('2001:db8:1:2:abcd:ef01:2345:6789'));
        $this->assertSame('203.0.113.7', Exclude::suggest('203.0.113.7'));

        foreach (['203.0.113.999', '10.0.0.0/40', 'bot'] as $bad) {
            try {
                Exclude::parse($bad);
                $this->fail("$bad should be rejected");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('exclude', $e->errors());
            }
        }
    }

    public function test_site_settings_save_exclusions(): void
    {
        $site = Site::create(['name' => 'Shop', 'origin' => 'https://shop.example']);
        $this->actingAs($this->admin())->put(route('site.update', $site), [
            'name' => 'Shop', 'origin' => 'https://shop.example', 'sample_rate' => 100, 'lab_interval_minutes' => 360,
            'exclude' => "203.0.113.7\r\nUptimeRobot",
        ])->assertSessionHasNoErrors();
        $this->assertSame(['203.0.113.7', 'UptimeRobot'], $site->fresh()->exclude);
    }

    public function test_beacon_rate_limit_per_visitor(): void
    {
        $site = Site::create(['name' => 'Shop', 'origin' => 'https://shop.example']);
        Redis::shouldReceive('rpush')->times(BeaconController::PER_IP_PER_MINUTE);

        for ($i = 0; $i < BeaconController::PER_IP_PER_MINUTE + 5; $i++) {
            $this->call('POST', '/api/beacon', [], [], [], ['REMOTE_ADDR' => '162.158.0.1', 'HTTP_CF_CONNECTING_IP' => '203.0.113.9'], $this->beacon($site));
        }
        // Someone else behind the same Cloudflare edge still gets through.
        Redis::shouldReceive('rpush')->once();
        $this->call('POST', '/api/beacon', [], [], [], ['REMOTE_ADDR' => '162.158.0.1', 'HTTP_CF_CONNECTING_IP' => '203.0.113.10'], $this->beacon($site));
    }

    public function test_deploy_markers_need_the_site_token(): void
    {
        $site = Site::create(['name' => 'Shop', 'origin' => 'https://shop.example']);

        $this->postJson('/api/deploys', ['release' => 'v1'])->assertUnauthorized();
        $this->postJson('/api/deploys', ['release' => 'v1'], ['Authorization' => 'Bearer wrong'])->assertUnauthorized();
        $this->postJson('/api/deploys', ['release' => 'v1.2', 'note' => 'Hi'], ['Authorization' => 'Bearer '.$site->deploy_token])->assertCreated();
        $this->assertSame('v1.2', $site->deploys()->first()->release);
    }
}
