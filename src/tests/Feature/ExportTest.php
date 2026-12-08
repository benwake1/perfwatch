<?php

namespace Tests\Feature;

use App\Models\ShareLink;
use App\Models\Site;
use App\Models\User;
use Tests\TestCase;

/** CSV downloads of Pages and Lab tests, and the ready-made CI configs. */
class ExportTest extends TestCase
{
    private function rows(string $csv): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv);

        return array_map('str_getcsv', array_values(array_filter(explode("\n", trim($csv)))));
    }

    public function test_pages_csv_has_a_row_per_page_and_follows_the_filters(): void
    {
        $site = $this->demoSite();
        $this->actingAs($this->admin());

        $res = $this->get(route('site.pages.csv', $site).'?range=30d')->assertOk();
        $this->assertStringContainsString('text/csv', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment; filename=', $res->headers->get('Content-Disposition'));
        $all = $this->rows($res->streamedContent());
        $this->assertSame(['Path', 'Page type', 'Page views', 'Estimated page views', 'LCP p75 (ms)'], array_slice($all[0], 0, 5));
        $this->assertGreaterThan(2, count($all));
        $total = array_sum(array_map(fn ($r) => (int) $r[2], array_slice($all, 1)));

        $mobile = $this->rows($this->get(route('site.pages.csv', $site).'?range=30d&device=mobile')->streamedContent());
        $mobileTotal = array_sum(array_map(fn ($r) => (int) $r[2], array_slice($mobile, 1)));
        $this->assertGreaterThan(0, $mobileTotal);
        $this->assertLessThan($total, $mobileTotal);
    }

    public function test_lab_csv_has_the_latest_run_per_page_and_device_and_defuses_formulas(): void
    {
        $site = Site::create(['name' => 'Shop', 'origin' => 'https://shop.example']);
        self::clickhouse("INSERT INTO lab_runs (site_id, run_at, url, path, device, runs, score, lcp, tbt, lcp_element, opportunities, error, source) VALUES
            ({$site->id}, '2026-11-20 10:00:00', 'https://shop.example/', '/', 'mobile', 1, 70, 3000, 100, '', '', '', 'local'),
            ({$site->id}, '2026-11-21 10:00:00', 'https://shop.example/', '/', 'mobile', 1, 88, 2100, 80, '', '', '', 'local'),
            ({$site->id}, '2026-11-21 11:00:00', 'https://shop.example/cart', '/cart', 'desktop', 1, 0, 0, 0, '', '', '=HYPERLINK(\"x\")', 'local')");
        $this->actingAs($this->admin());

        $rows = $this->rows($this->get(route('site.lab.csv', $site))->assertOk()->streamedContent());
        $this->assertCount(3, $rows);
        $home = collect($rows)->first(fn ($r) => $r[0] === 'https://shop.example/');
        $this->assertSame(['mobile', 'PerfWatch lab', '2026-11-21 10:00:00 UTC', '88'], array_slice($home, 1, 4));
        $cart = collect($rows)->first(fn ($r) => $r[0] === 'https://shop.example/cart');
        $this->assertStringStartsWith("'=", end($cart));
    }

    public function test_exports_follow_site_access(): void
    {
        $site = Site::create(['name' => 'Shop', 'origin' => 'https://shop.example']);
        $other = Site::create(['name' => 'Other', 'origin' => 'https://other.example']);
        $client = User::create(['name' => 'C', 'email' => 'c@example.test', 'password' => 'secret-password', 'role' => 'viewer', 'all_sites' => false]);
        $client->sites()->sync([$site->id]);

        $this->actingAs($client)->get(route('site.lab.csv', $site))->assertOk();
        $this->get(route('site.lab.csv', $other))->assertNotFound();
        $this->get(route('site.pages.csv', $other))->assertNotFound();

        auth()->logout();
        $this->flushSession();
        $this->get(route('site.lab.csv', $site))->assertRedirect(route('login'));
        [, $token] = ShareLink::issue($site, 'Client');
        $this->get(route('share.open', $token));
        $this->get(route('site.lab.csv', $site))->assertOk();
    }

    public function test_settings_offer_a_workflow_without_the_token_in_it(): void
    {
        $site = Site::create(['name' => 'Shop', 'origin' => 'https://shop.example']);
        $this->actingAs($this->admin());
        $props = fn () => $this->get(route('site.settings', $site))->assertOk()->viewData('page')['props'];

        $ci = $props()['ci'];
        foreach (['github', 'bitbucket'] as $provider) {
            $this->assertStringContainsString(rtrim(config('app.url'), '/'), $ci[$provider]);
            $this->assertStringNotContainsString($site->deploy_token, $ci[$provider]);
            $this->assertStringNotContainsString('staging', $ci[$provider]);
            $this->assertIsArray(\Symfony\Component\Yaml\Yaml::parse($ci[$provider]));
        }
        $this->assertStringContainsString('${{ secrets.PERFWATCH_TOKEN }}', $ci['github']);

        $site->update(['staging_hosts' => ['staging.shop.example']]);
        $ci = $props()['ci'];
        $gh = \Symfony\Component\Yaml\Yaml::parse($ci['github']);
        $this->assertSame('check', $gh['jobs']['staging-check']['steps'][0]['with']['mode']);
        $this->assertSame('https://staging.shop.example', $gh['jobs']['staging-check']['steps'][0]['with']['base-url']);
        $this->assertSame('write', $gh['jobs']['staging-check']['permissions']['pull-requests']);
        $this->assertArrayHasKey('pull_request', $gh['on']);
        $bb = \Symfony\Component\Yaml\Yaml::parse($ci['bitbucket']);
        $this->assertContains('export PERFWATCH_BASE_URL=https://staging.shop.example', $bb['pipelines']['pull-requests']['**'][0]['step']['script']);
        $this->assertContains('perfwatch deploy', $bb['pipelines']['branches']['main'][0]['step']['script']);
    }
}
