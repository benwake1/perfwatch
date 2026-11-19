<?php

namespace Tests\Feature;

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
            ->assertSee('Core Web Vitals assessment')
            ->assertSee('Product page')
            ->assertSee('page type × device', false);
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
}
