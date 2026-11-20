<?php

namespace Tests\Feature;

use App\Http\Controllers\BeaconController;
use App\Models\Site;
use Illuminate\Support\Facades\Redis;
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

    public function test_beacon_rate_limit_per_visitor(): void
    {
        $site = Site::create(['name' => 'Shop', 'origin' => 'https://shop.example']);
        Redis::shouldReceive('rpush')->times(BeaconController::PER_IP_PER_MINUTE);

        for ($i = 0; $i < BeaconController::PER_IP_PER_MINUTE + 5; $i++) {
            $this->call('POST', '/api/beacon', [], [], [], ['HTTP_CF_CONNECTING_IP' => '203.0.113.9'], $this->beacon($site));
        }
        // Someone else behind the same Cloudflare edge still gets through.
        Redis::shouldReceive('rpush')->once();
        $this->call('POST', '/api/beacon', [], [], [], ['HTTP_CF_CONNECTING_IP' => '203.0.113.10'], $this->beacon($site));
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
