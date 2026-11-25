<?php

namespace Tests\Feature;

use App\Models\LabTask;
use App\Models\Site;
use App\Support\A11y\Grade;
use App\Support\A11y\Registry;
use App\Support\A11y\Scans;
use App\Support\A11y\UrlImport;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** The accessibility scanner: WCAG and law data, grading, URL import, queueing, the page and the export. */
class AccessibilityTest extends TestCase
{
    /** @var list<array> */
    private array $queued = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::clickhouse('TRUNCATE TABLE IF EXISTS a11y_scans');
        self::clickhouse('TRUNCATE TABLE IF EXISTS a11y_instances');
        $this->queued = [];
        Redis::shouldReceive('rpush')->andReturnUsing(function ($key, ...$jobs) {
            foreach ($jobs as $json) {
                $this->queued[] = ['queue' => $key] + json_decode($json, true);
            }

            return count($this->queued);
        });
    }

    private function site(array $extra = []): Site
    {
        return Site::create(['name' => 'Shop', 'origin' => 'https://www.shop.example',
            'lab_urls' => ['https://www.shop.example/', 'https://www.shop.example/basket'], 'staging_hosts' => ['staging.shop.example']] + $extra);
    }

    /** One page scan as the worker writes it, and its failing elements. */
    private function scanRow(LabTask $task, string $path, string $device, array $rules, array $instances = [], string $type = 'Home', string $error = ''): void
    {
        self::clickhouse(sprintf(
            "INSERT INTO a11y_scans (site_id, task_id, run_at, url, path, page_type, device, axe_version, rules, violations, incomplete, error, ms) VALUES (%d, '%s', now(), 'https://www.shop.example%s', '%s', '%s', '%s', '4.14.0', '%s', %d, 0, '%s', 1000)",
            $task->site_id, $task->id, $path, $path, $type, $device, addslashes(json_encode($rules)), count($instances), addslashes($error)));
        foreach ($instances as $i) {
            self::clickhouse(sprintf(
                "INSERT INTO a11y_instances (site_id, task_id, run_at, url, path, page_type, device, fingerprint, rule, kind, impact, criteria, selector, html, summary, help, help_url) VALUES (%d, '%s', now(), 'https://www.shop.example%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', [%s], '%s', '%s', 'Fix it', '%s', 'https://dequeuniversity.com/rules/axe/4.14/%s')",
                $task->site_id, $task->id, $path, $path, $type, $device, $i['fp'], $i['rule'], $i['kind'] ?? 'fail', $i['impact'],
                implode(',', array_map(fn ($c) => "'$c'", $i['criteria'])), addslashes($i['selector'] ?? 'img'), addslashes($i['html'] ?? '<img>'), addslashes($i['help'] ?? 'Images must have alt text'), $i['rule']));
        }
    }

    private function task(Site $site, string $status = 'done', int $expected = 2): LabTask
    {
        return LabTask::create(['site_id' => $site->id, 'kind' => 'a11y', 'name' => 'Accessibility scan', 'status' => $status,
            'spec' => ['pages' => $expected / 2, 'devices' => Scans::DEVICES, 'trigger' => 'manual'], 'expected' => $expected]);
    }

    private const IMAGE_ALT = ['id' => 'image-alt', 'outcome' => 'fail', 'impact' => 'critical', 'criteria' => ['1.1.1']];

    private const CONTRAST_PASS = ['id' => 'color-contrast', 'outcome' => 'pass', 'impact' => null, 'criteria' => ['1.4.3']];

    public function test_wcag_criteria_counts_match_each_version_and_level(): void
    {
        $counts = [];
        foreach (Registry::targets() as $key => $t) {
            $counts[$key] = count(Registry::criteriaFor($t['wcag'], $t['level']));
        }
        $this->assertSame(['2.0-A' => 25, '2.0-AA' => 38, '2.0-AAA' => 61, '2.1-A' => 30, '2.1-AA' => 50, '2.1-AAA' => 78, '2.2-A' => 31, '2.2-AA' => 55, '2.2-AAA' => 86], $counts);
        // 4.1.1 Parsing is in 2.0 and 2.1 but was removed in 2.2.
        $this->assertContains('4.1.1', Registry::criteriaFor('2.1', 'A'));
        $this->assertNotContains('4.1.1', Registry::criteriaFor('2.2', 'A'));
    }

    public function test_laws_give_what_applies_now_and_what_is_coming(): void
    {
        $eaa = Registry::law('eaa');
        $this->assertSame(['2.1', 'AA'], [Registry::current($eaa, '2026-11-25')['wcag'], Registry::current($eaa, '2026-11-25')['level']]);
        $this->assertSame('2.2', Registry::upcoming($eaa, '2026-11-25')[0]['wcag']);
        $this->assertNull(Registry::current(Registry::law('eaa'), '2020-01-01'));
        foreach (Registry::laws() as $law) {
            $this->assertNotEmpty($law['sources'], $law['id']);
            foreach ($law['obligations'] as $o) {
                $this->assertArrayHasKey("{$o['wcag']}-{$o['level']}", Registry::targets(), $law['id']);
            }
        }
        $this->assertSame(['wcag22aa'], Registry::siteLaws($this->site()));
        $this->assertSame('2.2-AA', Registry::siteTarget($this->site(['a11y_target' => 'nonsense'])));
    }

    public function test_grades_cap_on_serious_failures_and_count_breadth(): void
    {
        $criteria = Registry::criteriaFor('2.2', 'AA');
        $clean = Grade::compute($criteria, ['1.1.1' => ['pass'], '1.4.3' => ['pass']], [], 4);
        $this->assertSame('A', $clean['grade']);
        $this->assertSame(100.0, (float) $clean['score']);
        $this->assertSame(2, $clean['counts']['pass']);
        $this->assertGreaterThan(0, $clean['counts']['untested']);

        // One minor failure keeps a high score; one critical failure can't be an A or B, however high the score.
        $minor = Grade::compute($criteria, ['1.1.1' => ['fail']], ['1.1.1' => ['impact' => 'minor', 'types' => ['Home'], 'elements' => 1]], 4);
        $critical = Grade::compute($criteria, ['1.1.1' => ['fail']], ['1.1.1' => ['impact' => 'critical', 'types' => ['Home'], 'elements' => 1]], 4);
        $this->assertGreaterThanOrEqual(90, $critical['score']);
        $this->assertContains($critical['grade'], ['C', 'D', 'F']);
        $this->assertGreaterThan($critical['score'], $minor['score']);

        // The same failure on every page type costs more than on one of them.
        $wide = Grade::compute($criteria, ['1.1.1' => ['fail']], ['1.1.1' => ['impact' => 'critical', 'types' => ['Home', 'Product', 'Basket', 'Search'], 'elements' => 9]], 4);
        $this->assertLessThan($critical['score'], $wide['score']);

        // Adding a failure never raises the score.
        $more = Grade::compute($criteria, ['1.1.1' => ['fail'], '2.4.2' => ['fail']],
            ['1.1.1' => ['impact' => 'critical', 'types' => ['Home'], 'elements' => 1], '2.4.2' => ['impact' => 'serious', 'types' => ['Home'], 'elements' => 1]], 4);
        $this->assertLessThan($critical['score'], $more['score']);
    }

    public function test_failing_aa_contrast_also_fails_aaa_contrast(): void
    {
        // axe skips text for the AAA rule when it already fails the AA one, so AAA would look like a pass.
        $g = Grade::compute(Registry::criteriaFor('2.2', 'AAA'), ['1.4.3' => ['fail'], '1.4.6' => ['pass']],
            ['1.4.3' => ['impact' => 'serious', 'types' => ['Home'], 'elements' => 3]], 1);
        $rows = collect($g['criteria'])->keyBy('id');
        $this->assertSame('fail', $rows['1.4.3']['status']);
        $this->assertSame('fail', $rows['1.4.6']['status']);
    }

    public function test_url_lists_come_from_sitemaps_csv_and_plain_text(): void
    {
        $xml = '<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://www.shop.example/a</loc></url><url><loc> https://www.shop.example/b </loc></url></urlset>';
        $this->assertSame(['https://www.shop.example/a', 'https://www.shop.example/b'], UrlImport::parse($xml));
        $this->assertSame(['https://www.shop.example/a'], UrlImport::parse(gzencode($xml === '' ? '' : str_replace('<url><loc> https://www.shop.example/b </loc></url>', '', $xml))));
        $this->assertSame(['https://www.shop.example/x', 'https://www.shop.example/y'], UrlImport::parse("Title,Address,Status\nHome,https://www.shop.example/x,200\nAbout,https://www.shop.example/y,200\n"));
        $this->assertSame(['https://www.shop.example/p'], UrlImport::parse("name;link\nP;https://www.shop.example/p"));
        $this->assertSame(['https://www.shop.example/1', 'https://www.shop.example/2'], UrlImport::parse("\xEF\xBB\xBFhttps://www.shop.example/1\r\n\r\nhttps://www.shop.example/2"));

        $index = UrlImport::fromXml('<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><sitemap><loc>https://www.shop.example/s1.xml</loc></sitemap></sitemapindex>');
        $this->assertSame(['https://www.shop.example/s1.xml'], $index['sitemaps']);

        // Entities aren't expanded and nothing is fetched while parsing.
        $evil = '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><urlset><url><loc>&e;</loc></url></urlset>';
        $this->assertStringNotContainsString('root:', implode(' ', UrlImport::parse($evil)));
    }

    public function test_imports_keep_only_the_sites_own_and_staging_pages(): void
    {
        $site = $this->site();
        $clean = UrlImport::clean($site, ['https://www.shop.example', 'https://www.shop.example/a#top', 'https://www.shop.example/a', 'https://staging.shop.example/b',
            'https://evil.example/', 'ftp://www.shop.example/f', 'not a url', 'http://127.0.0.1/']);
        $this->assertSame(['https://www.shop.example/', 'https://www.shop.example/a', 'https://staging.shop.example/b'], $clean['urls']);
        $this->assertSame(4, $clean['dropped']);
    }

    public function test_sitemaps_are_fetched_through_indexes_and_redirects_stay_on_allowed_hosts(): void
    {
        $site = $this->site();
        Http::fake([
            'https://www.shop.example/sitemap.xml' => Http::response('', 301, ['Location' => '/sitemap_index.xml']),
            'https://www.shop.example/sitemap_index.xml' => Http::response('<sitemapindex><sitemap><loc>https://www.shop.example/s1.xml</loc></sitemap><sitemap><loc>https://evil.example/s2.xml</loc></sitemap></sitemapindex>'),
            'https://www.shop.example/s1.xml' => Http::response('<urlset><url><loc>https://www.shop.example/p1</loc></url></urlset>'),
            'https://www.shop.example/away.xml' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest']),
            '*' => Http::response('nope', 500),
        ]);
        $got = UrlImport::fetchSitemap($site, 'https://www.shop.example/sitemap.xml');
        $this->assertSame(['https://www.shop.example/p1'], $got['urls']);
        $this->assertStringContainsString('evil.example', implode(' ', $got['errors']));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'evil.example'));

        try {
            UrlImport::fetchSitemap($site, 'https://www.shop.example/away.xml');
            $this->fail('A redirect to another host should not be followed.');
        } catch (ValidationException) {
        }
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '169.254'));
        $this->expectException(ValidationException::class);
        UrlImport::fetchSitemap($site, 'https://evil.example/sitemap.xml');
    }

    public function test_a_scan_queues_each_page_at_both_viewports_sampled_per_page_type(): void
    {
        $site = $this->site(['a11y_sample' => 2, 'staging_auth' => ['username' => 'team', 'password' => 'pw']]);
        $site->templates()->create(['name' => 'Product', 'pattern' => '/p/*']);
        $site->forceFill(['a11y_urls' => ['https://www.shop.example/p/1', 'https://www.shop.example/p/2', 'https://www.shop.example/p/3', 'https://staging.shop.example/about']])->save();

        $task = Scans::queue($site->fresh());
        $urls = array_values(array_unique(array_column($this->queued, 'url')));
        $this->assertSame(['https://www.shop.example/', 'https://www.shop.example/basket', 'https://www.shop.example/p/1', 'https://www.shop.example/p/2', 'https://staging.shop.example/about'], $urls);
        $this->assertSame(10, $task->expected);
        $this->assertCount(10, $this->queued);
        $this->assertSame('perf:a11y_jobs', $this->queued[0]['queue']);
        $this->assertSame(['desktop', 'mobile'], array_values(array_unique(array_column($this->queued, 'device'))));
        $this->assertSame('Product', collect($this->queued)->firstWhere('url', 'https://www.shop.example/p/1')['page_type']);
        // Staging login goes only with staging pages.
        $this->assertNull(collect($this->queued)->firstWhere('url', 'https://www.shop.example/')['auth']);
        $this->assertSame('team', collect($this->queued)->firstWhere('url', 'https://staging.shop.example/about')['auth']['username']);
        $this->assertNotNull($site->fresh()->a11y_last_queued_at);
    }

    public function test_a_scan_finishes_when_every_page_has_reported_and_is_graded(): void
    {
        $site = $this->site();
        $task = $this->task($site, 'running');
        $this->scanRow($task, '/', 'desktop', [self::IMAGE_ALT, self::CONTRAST_PASS], [['fp' => str_repeat('a', 20), 'rule' => 'image-alt', 'impact' => 'critical', 'criteria' => ['1.1.1']]]);
        $this->assertSame('running', Scans::refresh($task)->status);
        $this->scanRow($task, '/', 'mobile', [self::IMAGE_ALT, self::CONTRAST_PASS], [['fp' => str_repeat('a', 20), 'rule' => 'image-alt', 'impact' => 'critical', 'criteria' => ['1.1.1']]]);
        $this->assertSame('done', \App\Support\LabTasks::refresh($task->fresh())->status);

        $in = Scans::gradeInputs($task, \App\Support\ClickHouse::make());
        $this->assertSame(['fail'], $in['outcomes']['1.1.1']);
        $this->assertSame(2, $in['failures']['1.1.1']['elements']);
        $grades = Scans::grades($site, $in, '2026-11-25');
        $this->assertCount(9, $grades['wcag']);
        $this->assertSame('fail', collect($grades['wcag']['2.0-A']['criteria'])->firstWhere('id', '1.1.1')['status']);
        $this->assertSame('pass', collect($grades['wcag']['2.2-AA']['criteria'])->firstWhere('id', '1.4.3')['status']);
        $this->assertSame('wcag22aa', $grades['laws'][0]['id']);
    }

    public function test_issues_are_grouped_and_compared_with_the_previous_scan(): void
    {
        $site = $this->site();
        $old = $this->task($site);
        $old->forceFill(['created_at' => now()->subDay()])->save();
        $this->scanRow($old, '/', 'desktop', [self::IMAGE_ALT], [
            ['fp' => str_repeat('a', 20), 'rule' => 'image-alt', 'impact' => 'critical', 'criteria' => ['1.1.1']],
            ['fp' => str_repeat('c', 20), 'rule' => 'label', 'impact' => 'critical', 'criteria' => ['4.1.2'], 'help' => 'Form elements must have labels'],
        ]);
        $new = $this->task($site);
        $this->scanRow($new, '/', 'desktop', [self::IMAGE_ALT], [
            ['fp' => str_repeat('a', 20), 'rule' => 'image-alt', 'impact' => 'critical', 'criteria' => ['1.1.1']],
            ['fp' => str_repeat('b', 20), 'rule' => 'link-name', 'impact' => 'serious', 'criteria' => ['2.4.4', '4.1.2'], 'help' => 'Links must have discernible text'],
        ]);
        $this->scanRow($new, '/basket', 'desktop', [self::IMAGE_ALT], [['fp' => str_repeat('a', 20), 'rule' => 'image-alt', 'impact' => 'critical', 'criteria' => ['1.1.1']]], 'Basket');

        $ch = \App\Support\ClickHouse::make();
        $issues = collect(Scans::issues($new, $ch))->keyBy('rule');
        $this->assertSame(2, $issues['image-alt']['pages']);
        $this->assertSame('still', $issues['image-alt']['change']);
        $this->assertSame('new', $issues['link-name']['change']);
        $this->assertSame('image-alt', array_key_first($issues->all()), 'critical before serious');
        $this->assertSame(['label'], array_column(Scans::fixed($new, $ch), 'rule'));
    }

    public function test_the_page_shows_grades_laws_and_elements_and_exports_them(): void
    {
        $site = $this->site(['a11y_laws' => ['eaa', 'psbar'], 'a11y_target' => '2.1-AA']);
        $task = $this->task($site);
        $this->scanRow($task, '/', 'desktop', [self::IMAGE_ALT], [['fp' => str_repeat('a', 20), 'rule' => 'image-alt', 'impact' => 'critical', 'criteria' => ['1.1.1'], 'html' => '=HYPERLINK("x")']]);
        $viewer = $this->viewer();

        $this->actingAs($viewer)->get("/sites/{$site->id}/accessibility")->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Accessibility')
            ->where('target', '2.1-AA')
            ->where('report.id', $task->id)
            ->where('report.grades', fn ($g) => $g['2.1-AA']['counts']['fail'] === 1 && $g['2.2-AAA']['coverage']['total'] === 86)
            ->has('report.grades', 9)
            ->where('report.laws.0.id', 'eaa')
            ->where('report.laws.0.target', '2.1-AA')
            ->where('report.laws.0.upcoming.0.target', '2.2-AA')
            ->where('report.issues.0.rule', 'image-alt')
            ->where('urls.import', null)
            ->where('urls.settings', null)
            ->etc());

        $csv = $this->actingAs($viewer)->get("/sites/{$site->id}/accessibility.csv?scan={$task->id}")->assertOk()->streamedContent();
        $this->assertStringContainsString('Images must have alt text', $csv);
        $this->assertStringContainsString('EAA', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv, 'formulas are defused');

        $json = $this->actingAs($viewer)->getJson("/sites/{$site->id}/accessibility/elements?scan={$task->id}&fingerprint=".str_repeat('a', 20))->assertOk()->json('elements');
        $this->assertCount(1, $json);
        $this->actingAs($viewer)->getJson("/sites/{$site->id}/accessibility/elements?scan={$task->id}&fingerprint=nope")->assertStatus(422);
    }

    public function test_only_admins_import_pages_and_change_settings(): void
    {
        $site = $this->site();
        $viewer = $this->viewer();
        $this->actingAs($viewer)->post("/sites/{$site->id}/accessibility/urls", ['text' => 'https://www.shop.example/x', 'mode' => 'replace'])->assertForbidden();
        $this->actingAs($viewer)->put("/sites/{$site->id}/accessibility/settings", ['target' => '2.2-AAA', 'sample' => 5])->assertForbidden();

        $admin = $this->admin();
        $this->actingAs($admin)->post("/sites/{$site->id}/accessibility/urls", ['text' => "https://www.shop.example/x\nhttps://evil.example/", 'mode' => 'replace'])->assertRedirect();
        $this->assertSame(['https://www.shop.example/x'], $site->fresh()->a11y_urls);
        $file = UploadedFile::fake()->createWithContent('pages.csv', "url\nhttps://www.shop.example/y\n");
        $this->actingAs($admin)->post("/sites/{$site->id}/accessibility/urls", ['file' => $file, 'mode' => 'add'])->assertRedirect();
        $this->assertSame(['https://www.shop.example/x', 'https://www.shop.example/y'], $site->fresh()->a11y_urls);
        $this->actingAs($admin)->post("/sites/{$site->id}/accessibility/urls", ['text' => 'https://evil.example/', 'mode' => 'replace'])->assertSessionHasErrors('text');
        $this->assertCount(2, $site->fresh()->a11y_urls);

        $this->actingAs($admin)->put("/sites/{$site->id}/accessibility/settings", ['target' => '2.2-AAA', 'laws' => ['ada-title-ii'], 'sample' => 10, 'weekly' => true])->assertRedirect();
        $site->refresh();
        $this->assertSame(['2.2-AAA', ['ada-title-ii'], 10, true], [$site->a11y_target, $site->a11y_laws, (int) $site->a11y_sample, $site->a11y_weekly]);
        $this->actingAs($admin)->put("/sites/{$site->id}/accessibility/settings", ['target' => '3.0-AA', 'sample' => 7])->assertSessionHasErrors(['target', 'sample']);

        $this->actingAs($admin)->delete("/sites/{$site->id}/accessibility/urls")->assertRedirect();
        $this->assertNull($site->fresh()->a11y_urls);
    }

    public function test_scan_now_and_the_weekly_schedule_queue_scans_but_not_twice(): void
    {
        $site = $this->site(['a11y_weekly' => true]);
        $viewer = $this->viewer();
        $this->actingAs($viewer)->post("/sites/{$site->id}/accessibility/scan")->assertRedirect("/sites/{$site->id}/accessibility");
        $this->assertSame(1, LabTask::where('kind', 'a11y')->count());
        $this->actingAs($viewer)->post("/sites/{$site->id}/accessibility/scan")->assertSessionHas('status', 'A scan is already running.');
        $this->artisan('perf:a11y')->assertSuccessful();
        $this->assertSame(1, LabTask::where('kind', 'a11y')->count(), 'queued today, so not due');

        LabTask::query()->update(['status' => 'done']);
        $site->forceFill(['a11y_last_queued_at' => now()->subDays(8)])->save();
        $this->artisan('perf:a11y')->assertSuccessful();
        $this->assertSame(2, LabTask::where('kind', 'a11y')->count());
        $this->assertSame(['manual', 'weekly'], LabTask::where('kind', 'a11y')->get()->map(fn ($t) => $t->spec['trigger'])->sort()->values()->all());
    }
}
