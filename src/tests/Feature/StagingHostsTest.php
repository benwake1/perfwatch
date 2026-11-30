<?php

namespace Tests\Feature;

use App\Models\Site;
use App\Support\Hosts;
use App\Support\SetupChecks;
use Illuminate\Support\Facades\Redis;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** A copy of the live database on staging keeps the live key; its page views mustn't count as live ones. */
class StagingHostsTest extends TestCase
{
    private const SITE = ['id' => 1, 'host' => 'shop.example', 'live_hosts' => [], 'staging_hosts' => ['shop-example.agency.dev']];

    public function test_which_hosts_count(): void
    {
        foreach (['shop.example', 'www.shop.example', 'uk.shop.example', 'SHOP.EXAMPLE', 'shop.example.', 'latest.shop.example', 'devices.shop.example'] as $host) {
            $this->assertNull(Hosts::leftOut($host, self::SITE), $host);
        }
        foreach (['staging.shop.example', 'staging2.shop.example', 'uk-staging.shop.example', 'dev.uk.shop.example', 'uat.shop.example',
            'demo.shop.example', 'preview-123.shop.example', 'shop-example.agency.dev'] as $host) {
            $this->assertSame('staging', Hosts::leftOut($host, self::SITE), $host);
        }
        foreach (['', 'other.example', 'shop.example.evil.test', 'staging.other.example'] as $host) {
            $this->assertSame('other', Hosts::leftOut($host, self::SITE), $host);
        }
    }

    public function test_the_list_counts_hosts_that_would_be_left_out(): void
    {
        $site = ['live_hosts' => ['demo.shop.example', '*.preview.shop.example', 'shop.other.example']] + self::SITE;

        $this->assertNull(Hosts::leftOut('demo.shop.example', $site));
        $this->assertNull(Hosts::leftOut('pr-12.preview.shop.example', $site));
        $this->assertNull(Hosts::leftOut('shop.other.example', $site));
        $this->assertSame('staging', Hosts::leftOut('staging.shop.example', $site));
        $this->assertSame('other', Hosts::leftOut('preview.shop.example.test', $site));
    }

    public function test_a_site_whose_own_host_looks_like_staging_still_counts(): void
    {
        $site = ['id' => 7, 'host' => 'demo.ostro.example'];

        $this->assertNull(Hosts::leftOut('demo.ostro.example', $site));
        $this->assertSame('staging', Hosts::leftOut('dev.demo.ostro.example', $site));
    }

    public function test_the_list_is_parsed_and_checked(): void
    {
        $this->assertSame(['demo.shop.example', '*.preview.shop.example', 'shop.other.example'],
            Hosts::parse("https://Demo.Shop.Example/path\n*.preview.shop.example\n\nshop.other.example:8443, demo.shop.example"));

        foreach (['not a host', 'localhost', '*', 'http://'] as $bad) {
            try {
                Hosts::parse($bad);
                $this->fail("$bad was accepted");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('live_hosts', $e->errors());
            }
        }
    }

    public function test_staging_beacons_are_left_out_and_remembered(): void
    {
        $site = Site::create(['name' => 'Shop', 'origin' => 'https://shop.example']);
        Redis::shouldReceive('rpush')->never();
        Redis::shouldReceive('hexists')->once()->andReturn(false);
        Redis::shouldReceive('hlen')->once()->andReturn(0);
        Redis::shouldReceive('hincrby')->once()->withArgs(fn ($key, $host, $n) => str_starts_with($key, "perf:left-out:{$site->id}:") && $host === 'staging.shop.example');
        Redis::shouldReceive('expire')->once();

        $this->call('POST', '/api/beacon', [], [], [], [], json_encode(['key' => $site->public_key, 'pv' => 'pv-1', 'url' => 'https://staging.shop.example/', 'lcp' => 1800]))->assertNoContent();
    }

    public function test_a_listed_host_is_counted(): void
    {
        $site = Site::create(['name' => 'Shop', 'origin' => 'https://shop.example', 'live_hosts' => ['demo.shop.example']]);
        Redis::shouldReceive('rpush')->once();

        $this->call('POST', '/api/beacon', [], [], [], [], json_encode(['key' => $site->public_key, 'pv' => 'pv-1', 'url' => 'https://demo.shop.example/', 'lcp' => 1800]))->assertNoContent();
    }

    public function test_recently_left_out_adds_up_the_week_and_drops_hosts_now_counted(): void
    {
        $now = 1_800_000_000;
        Redis::shouldReceive('hgetall')->times(Hosts::LEFT_OUT_DAYS)->andReturn(
            ['staging.shop.example' => '5', 'demo.shop.example' => '40'],
            ['demo.shop.example' => '2'],
            [], [], [], [], [],
        );

        $this->assertSame([['host' => 'demo.shop.example', 'views' => 42], ['host' => 'staging.shop.example', 'views' => 5]],
            Hosts::recentlyLeftOut(1, [], $now));

        Redis::shouldReceive('hgetall')->andReturn(['staging.shop.example' => '5', 'demo.shop.example' => '40']);
        $site = ['live_hosts' => ['demo.shop.example']] + self::SITE;
        $this->assertSame([['host' => 'staging.shop.example', 'views' => 35]], Hosts::recentlyLeftOut(1, $site, $now));
    }

    public function test_the_overview_mentions_a_busy_left_out_host(): void
    {
        $checks = SetupChecks::leftOut([['host' => 'demo.shop.example', 'views' => 900], ['host' => 'dev.shop.example', 'views' => 3]], '/sites/1/settings');

        $this->assertCount(1, $checks);
        $this->assertSame('left-out:demo.shop.example', $checks[0]['id']);
        $this->assertSame('/sites/1/settings#s-live-hosts', $checks[0]['href']);
    }

    public function test_site_settings_save_the_list(): void
    {
        $site = Site::create(['name' => 'Shop', 'origin' => 'https://shop.example']);
        $form = ['name' => 'Shop', 'origin' => 'https://shop.example', 'sample_rate' => 100, 'lab_interval_minutes' => 360];

        $this->actingAs($this->admin())->put(route('site.update', $site), $form + ['live_hosts' => "demo.shop.example\r\n"])->assertSessionHasNoErrors();
        $this->assertSame(['demo.shop.example'], $site->fresh()->live_hosts);
        $this->assertSame(['demo.shop.example'], Site::lookup($site->public_key)['live_hosts']);

        $this->put(route('site.update', $site), $form + ['live_hosts' => 'nope'])->assertSessionHasErrors('live_hosts');
        $this->put(route('site.update', $site), $form)->assertSessionHasNoErrors();
        $this->assertNull($site->fresh()->live_hosts);
    }
}
