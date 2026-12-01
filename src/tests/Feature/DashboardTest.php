<?php

namespace Tests\Feature;

use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Every dashboard page renders with real (synthetic) data, across ranges and filters. */
class DashboardTest extends TestCase
{
    public function test_guests_are_sent_to_sign_in(): void
    {
        $site = $this->demoSite(50);
        $this->get(route('site', $site))->assertRedirect(route('login'));
    }

    public function test_every_page_renders_for_every_range(): void
    {
        $site = $this->demoSite();
        $this->actingAs($this->admin());

        $pages = [route('site', $site), route('site.pages', $site), route('site.third', $site), route('site.lab', $site), route('site.crux', $site), route('site.install', $site)];
        foreach (['lcp', 'inp', 'cls', 'fcp', 'ttfb'] as $m) {
            $pages[] = route('site.metric', [$site, 'metric' => $m]);
        }
        $from = gmdate('Y-m-d\T00:00', time() - 3 * 86400);
        $to = gmdate('Y-m-d\T00:00', time() - 2 * 86400);
        $queries = [[], ['range' => '1h'], ['range' => '24h'], ['range' => '3d'], ['range' => '14d'], ['range' => '28d'], ['range' => '30d'], ['range' => '90d'],
            ['from' => $from, 'to' => $to], ['device' => 'mobile', 'type' => 'Product page']];

        foreach ($pages as $url) {
            foreach ($queries as $q) {
                $res = $this->get($url.($q ? '?'.http_build_query($q) : ''));
                $this->assertSame(200, $res->status(), "$url ".json_encode($q).' '.$res->exception?->getMessage());
            }
        }
    }

    public function test_overview_shows_data(): void
    {
        $site = $this->demoSite();
        $this->actingAs($this->admin());

        $this->get(route('site', $site).'?range=28d')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Overview', false)
                ->where('filters.range', '28d')
                ->where('summary.lcp_n', fn ($n) => $n > 0)
                ->has('trend', fn (Assert $t) => $t->etc())
                ->where('pageTypes', fn ($rows) => collect($rows)->contains('value', 'Product page'))
                ->where('heatmap', fn ($rows) => count($rows) > 1)
                ->etc());
    }

    /** The trend's slots line up with ClickHouse's buckets, so views land in the slot they belong to. */
    public function test_new_ranges_put_views_in_the_right_slots(): void
    {
        $this->actingAs($this->admin());
        $site = \App\Models\Site::create(['name' => 'New', 'origin' => 'https://new.example']);
        $recent = time() - 10 * 3600;
        $older = time() - 10 * 86400;
        $rows = [];
        foreach ([[$recent, 3], [$older, 2]] as [$t, $n]) {
            for ($i = 0; $i < $n; $i++) {
                $at = gmdate('Y-m-d H:i:s', $t + $i);
                $rows[] = "({$site->id}, 'pv-$t-$i', '$at', '$at', 'https://new.example/', '/', 1, 1800)";
            }
        }
        self::clickhouse('INSERT INTO pageviews (site_id, pv_id, started_at, received_at, url, path, sample_rate, lcp) VALUES '.implode(',', $rows));

        $slots = fn (string $range) => collect($this->get(route('site', $site)."?range=$range")->assertOk()
            ->viewData('page')['props']['trend'])->filter(fn ($r) => (int) $r['views'] > 0)->mapWithKeys(fn ($r) => [substr($r['t'], 0, 16) => (int) $r['views']])->all();

        // 3 days: 3-hour slots; the older views are out of range.
        $this->assertSame([gmdate('Y-m-d H:i', intdiv($recent, 10800) * 10800) => 3], $slots('3d'));
        $this->assertCount(25, $this->get(route('site', $site).'?range=3d')->viewData('page')['props']['trend']);
        // 24 hours: hourly.
        $this->assertSame([gmdate('Y-m-d H:00', $recent) => 3], $slots('24h'));
        // 14 and 30 days: daily, both groups.
        $daily = [gmdate('Y-m-d', $older) => 2, gmdate('Y-m-d', $recent) => 3];
        ksort($daily);
        $this->assertSame($daily, $slots('14d'));
        $this->assertSame($daily, $slots('30d'));
        $this->assertCount(31, $this->get(route('site', $site).'?range=30d')->viewData('page')['props']['trend']);
    }

    public function test_empty_site_renders(): void
    {
        $this->actingAs($this->admin());
        $site = \App\Models\Site::create(['name' => 'Empty', 'origin' => 'https://empty.example']);
        foreach ([route('site', $site), route('site.metric', [$site, 'metric' => 'lcp']), route('site.lab', $site), route('site.pages', $site)] as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_viewers_cannot_open_admin_pages(): void
    {
        $site = $this->demoSite(50);
        $this->actingAs($this->viewer());
        $this->get(route('site', $site))->assertOk();
        $this->get(route('site.settings', $site))->assertForbidden();
        $this->get(route('users'))->assertForbidden();
    }

    public function test_app_pages_render_their_react_component(): void
    {
        $site = $this->demoSite(50);
        \App\Models\Site::create(['name' => 'Second shop', 'origin' => 'https://second.example']); // two sites, so / lists them
        $this->actingAs($this->admin());

        $pages = [
            route('sites') => 'Sites', route('users') => 'Users', route('account') => 'Account', route('settings') => 'Settings',
            route('site.create') => 'SiteSettings', route('site.settings', $site) => 'SiteSettings',
            route('site.releases', $site) => 'Releases', route('site.lab', $site) => 'Lab', route('site.crux', $site) => 'Crux',
            route('site.install', $site) => 'Install', route('site.pages', $site) => 'Pages', route('site.third', $site) => 'ThirdParties',
        ];
        foreach ($pages as $url => $component) {
            $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->component($component)->has('nav'));
        }
        // The deploy token is a secret: only admins get it.
        $this->get(route('site.settings', $site))->assertInertia(fn (Assert $page) => $page->where('exists', true)->has('deployCmd')->has('shares')->etc());
        $this->actingAs($this->viewer())->get(route('site.install', $site))->assertInertia(fn (Assert $page) => $page->where('deployToken', null)->etc());
    }

    public function test_sign_in_pages_use_react(): void
    {
        $this->get(route('setup'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Setup'));
        $this->admin();
        $this->get(route('setup'))->assertNotFound();
        $this->get(route('login'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Login')->has('providers')->where('nav', null));
    }
}
