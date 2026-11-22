<?php

namespace Tests\Feature;

use App\Models\Site;
use App\Support\StatusPage;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** The opt-in public status page. */
class StatusPageTest extends TestCase
{
    private function site(array $extra = []): Site
    {
        return Site::create($extra + ['name' => 'Shop', 'origin' => 'https://shop.example', 'uptime_enabled' => true,
            'uptime_state' => 'up', 'uptime_checked_at' => now(), 'uptime_changed_at' => now()->subDay(),
            'status_page_enabled' => true, 'status_page_slug' => StatusPage::newSlug()]);
    }

    /** Checks every 5 minutes ending now; $down lists the indexes (from the oldest) that failed. */
    private function checks(Site $site, int $n, array $down = []): void
    {
        $rows = [];
        $from = time() - $n * 300;
        for ($i = 0; $i < $n; $i++) {
            $bad = in_array($i, $down, true);
            $rows[] = sprintf("(%d, '%s', %d, %d, %d, '%s')", $site->id, gmdate('Y-m-d H:i:s', $from + $i * 300), $bad ? 0 : 1, $bad ? 503 : 200, $bad ? 0 : 250, $bad ? 'HTTP 503 secret.internal' : '');
        }
        self::clickhouse('INSERT INTO uptime_checks (site_id, checked_at, ok, status, ms, error) VALUES '.implode(',', $rows));
    }

    public function test_off_or_wrong_slug_is_not_found(): void
    {
        $site = $this->site(['status_page_enabled' => false]);
        $this->get('/s/'.$site->status_page_slug)->assertNotFound();
        $this->get('/s/'.$site->status_page_slug.'.json')->assertNotFound();
        $site->update(['status_page_enabled' => true]);
        $this->get('/s/'.str_repeat('a', 24))->assertNotFound();
        $this->get('/s/'.str_repeat('a', 24).'.json')->assertNotFound();
        $this->get('/s/'.$site->status_page_slug)->assertOk();
    }

    public function test_public_page_needs_no_sign_in_and_is_noindex_by_default(): void
    {
        $site = $this->site();
        $this->checks($site, 20);
        $res = $this->get('/s/'.$site->status_page_slug)->assertOk()->assertSee('All systems operational')->assertSee('noindex', false);
        $this->assertSame('noindex, nofollow', $res->headers->get('X-Robots-Tag'));
        $res->assertDontSee('login')->assertDontSee('shop.example');

        Cache::flush();
        $site->update(['status_page_indexable' => true]);
        $this->get('/s/'.$site->status_page_slug)->assertOk()->assertDontSee('noindex', false);
    }

    public function test_json_has_correct_numbers_and_incidents(): void
    {
        $site = $this->site(['status_page_title' => 'Shop status']);
        // 100 checks, 5 minutes apart: indexes 10-14 failed (a 5-check run), index 50 failed alone (a blip).
        $this->checks($site, 100, [10, 11, 12, 13, 14, 50]);
        $d = $this->getJson('/s/'.$site->status_page_slug.'.json')->assertOk()->json();

        $this->assertSame('Shop status', $d['title']);
        $this->assertSame('up', $d['state']);
        $this->assertSame(94.0, (float) $d['uptime']['24h']);
        $this->assertSame(94.0, (float) $d['uptime']['90d']);
        $this->assertCount(1, $d['incidents']); // the single failure isn't an incident
        $this->assertSame(5 * 300, $d['incidents'][0]['seconds']);
        $this->assertNotNull($d['incidents'][0]['end']);
        $this->assertArrayNotHasKey('error', $d['incidents'][0]);
        $this->assertSame(96, count($d['hours']));
        $this->assertSame(6, array_sum(array_column($d['days'], 'failed')));
        $this->assertNull($d['median_ms']); // response times off
        $this->assertNull($d['hours'][95]['avg_ms']);
        $this->assertStringNotContainsString('secret.internal', json_encode($d));
    }

    public function test_response_times_only_when_opted_in(): void
    {
        $site = $this->site(['status_page_response_times' => true]);
        $this->checks($site, 20);
        $d = $this->getJson('/s/'.$site->status_page_slug.'.json')->json();
        $this->assertSame(250, $d['median_ms']);
        $this->assertContains(250, array_column($d['hours'], 'avg_ms'));
    }

    public function test_an_ongoing_outage_is_down_and_has_no_end(): void
    {
        $site = $this->site(['uptime_state' => 'down', 'uptime_fails' => 3]);
        $this->checks($site, 20, [15, 16, 17, 18, 19]);
        $d = $this->getJson('/s/'.$site->status_page_slug.'.json')->json();
        $this->assertSame('down', $d['state']);
        $this->assertNull($d['incidents'][0]['end']);
        $this->get('/s/'.$site->status_page_slug)->assertSee('Ongoing')->assertSee('Not responding');
    }

    public function test_degraded_and_unknown_states(): void
    {
        $site = $this->site(['uptime_fails' => 1]);
        $this->assertSame('degraded', $this->getJson('/s/'.$site->status_page_slug.'.json')->json('state'));
        Cache::flush();
        $site->update(['uptime_checked_at' => now()->subHours(2), 'uptime_fails' => 0]);
        $this->assertSame('unknown', $this->getJson('/s/'.$site->status_page_slug.'.json')->json('state'));
    }

    public function test_nothing_from_other_sites_leaks(): void
    {
        $site = $this->site();
        $other = Site::create(['name' => 'Secret Other', 'origin' => 'https://other.example', 'uptime_enabled' => true,
            'status_page_enabled' => true, 'status_page_slug' => StatusPage::newSlug()]);
        $this->checks($site, 20);
        $this->checks($other, 20, range(0, 19));

        $d = $this->getJson('/s/'.$site->status_page_slug.'.json')->json();
        $this->assertSame(100.0, (float) $d['uptime']['90d']);
        $this->assertSame([], $d['incidents']);
        $html = $this->get('/s/'.$site->status_page_slug)->getContent();
        $this->assertStringNotContainsString('Secret Other', $html);
        $this->assertStringNotContainsString('other.example', $html);
    }

    public function test_admin_settings_generate_regenerate_and_switch_off(): void
    {
        $site = Site::create(['name' => 'Shop', 'origin' => 'https://shop.example']);
        $admin = $this->admin();
        $this->actingAs($admin)->put(route('statuspage.update', $site), ['enabled' => true, 'title' => 'Shop', 'response_times' => true])->assertRedirect();
        $site->refresh();
        $this->assertTrue($site->status_page_enabled);
        $this->assertSame(24, strlen($site->status_page_slug));
        $this->assertTrue($site->status_page_response_times);
        $this->assertFalse($site->status_page_indexable);
        $old = $site->status_page_slug;
        $this->get('/s/'.$old)->assertOk();

        $this->actingAs($admin)->post(route('statuspage.regenerate', $site))->assertRedirect();
        $this->assertNotSame($old, $site->fresh()->status_page_slug);
        $this->get('/s/'.$old)->assertNotFound();

        $this->actingAs($admin)->put(route('statuspage.update', $site), ['title' => ''])->assertRedirect();
        $this->get('/s/'.$site->fresh()->status_page_slug)->assertNotFound();
    }

    public function test_only_admins_can_change_it(): void
    {
        $site = Site::create(['name' => 'Shop', 'origin' => 'https://shop.example']);
        $this->put(route('statuspage.update', $site), ['enabled' => true])->assertRedirect(route('login'));
        $this->assertFalse($site->fresh()->status_page_enabled);
    }

    public function test_the_page_is_cached_for_a_minute(): void
    {
        $site = $this->site();
        $this->checks($site, 10);
        $this->getJson('/s/'.$site->status_page_slug.'.json')->assertOk();
        $site->update(['status_page_title' => 'Changed behind the cache']);
        $this->assertNotSame('Changed behind the cache', $this->getJson('/s/'.$site->status_page_slug.'.json')->json('title'));
    }

    public function test_the_admin_status_route_is_untouched(): void
    {
        $this->assertSame('/status', route('status', [], false));
    }
}
