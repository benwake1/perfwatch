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
        $queries = [[], ['range' => '1h'], ['range' => '24h'], ['range' => '28d'], ['range' => '90d'],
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
