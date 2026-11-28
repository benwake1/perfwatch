<?php

namespace Tests\Feature;

use App\Models\Site;
use Tests\TestCase;

/** /api/rum-status: yes or no for plugins, by public key, and nothing more. */
class RumStatusTest extends TestCase
{
    public function test_an_unknown_or_odd_key_is_a_404(): void
    {
        $this->getJson('/api/rum-status?key=nope-nope')->assertNotFound()->assertExactJson(['site' => false]);
        $this->getJson('/api/rum-status?key=%22%3E')->assertNotFound();
        $this->getJson('/api/rum-status')->assertNotFound();
    }

    public function test_a_site_without_page_views_is_not_receiving(): void
    {
        $site = Site::create(['name' => 'Shop', 'origin' => 'https://shop.example']);
        $this->getJson('/api/rum-status?key='.$site->public_key)
            ->assertOk()
            ->assertExactJson(['site' => true, 'receiving' => false, 'last_seen' => null])
            ->assertHeader('Access-Control-Allow-Origin', '*');
    }

    public function test_a_site_with_page_views_says_when_only(): void
    {
        $site = Site::create(['name' => 'Shop', 'origin' => 'https://shop.example']);
        self::clickhouse("
            INSERT INTO pageviews (site_id, pv_id, started_at, received_at, url, path, sample_rate, lcp)
            SELECT {$site->id}, concat('s-', toString(number)), now() - INTERVAL 5 MINUTE, now() - INTERVAL 5 MINUTE,
                   'https://shop.example/', '/', 1, 1200
            FROM numbers(3)
        ");

        $json = $this->getJson('/api/rum-status?key='.$site->public_key)->assertOk()->json();
        $this->assertSame(['site', 'receiving', 'last_seen'], array_keys($json));
        $this->assertTrue($json['receiving']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:00Z$/', $json['last_seen']);
    }
}
