<?php

namespace Tests\Feature;

use App\Models\Site;
use App\Support\ClickHouse;
use App\Support\LabBudgets;
use App\Support\LabCompetitors;
use App\Support\LabRegressions;
use App\Support\Metrics;
use App\Support\Filters;
use Illuminate\Support\Facades\Redis;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Lab tests of competitor homepages: queued only when asked, compared on the Lab page, and kept out of everything else. */
class CompetitorLabTest extends TestCase
{
    private function shop(array $extra = []): Site
    {
        return Site::create($extra + ['name' => 'Shop', 'origin' => 'https://shop.example', 'lab_urls' => ['https://shop.example/'], 'lab_devices' => ['mobile'],
            'competitors' => ['https://rival.example/', 'https://other.example']]);
    }

    /** Hourly runs of one URL, oldest first, the last one $endAgo hours ago. */
    private function runs(Site $site, string $url, array $scores, string $source, int $lcp = 2000, int $endAgo = 1, string $device = 'mobile'): void
    {
        $n = count($scores);
        $values = [];
        foreach ($scores as $i => $score) {
            $ago = $n - $i - 1 + $endAgo;
            $values[] = "({$site->id}, now() - INTERVAL $ago HOUR, '$url', '/', '$device', 1, $score, $lcp, 150, 0.05, 900000, 40, '', '', '', '$source')";
        }
        self::clickhouse('INSERT INTO lab_runs (site_id, run_at, url, path, device, runs, score, lcp, tbt, cls, page_bytes, requests, lcp_element, opportunities, error, source) VALUES '.implode(', ', $values));
    }

    private function queued(Site $site, ?string $command = null): array
    {
        $jobs = [];
        Redis::shouldReceive('rpush')->andReturnUsing(function ($key, $json) use (&$jobs) {
            $jobs[] = json_decode($json, true);

            return count($jobs);
        });
        $command ? $this->artisan($command, ['site' => $site->id])->assertSuccessful() : LabCompetitors::queue($site);

        return $jobs;
    }

    public function test_nothing_is_queued_unless_the_setting_is_on(): void
    {
        $off = $this->shop();
        $this->assertFalse($off->fresh()->lab_competitors);
        $this->assertSame([], $this->queued($off, 'perf:lab-competitors'));
    }

    public function test_jobs_are_marked_and_limited(): void
    {
        $site = $this->shop(['lab_competitors' => true, 'competitors' => array_map(fn ($i) => "https://rival$i.example", range(1, 8)) + [8 => 'not a url', 9 => 'https://rival1.example/about']]);
        $jobs = $this->queued($site, 'perf:lab-competitors');
        // Mobile only, the first five homepages, each with the competitor marker.
        $this->assertCount(LabCompetitors::MAX, $jobs);
        $this->assertSame(['mobile'], array_values(array_unique(array_column($jobs, 'device'))));
        $this->assertSame(['competitor'], array_values(array_unique(array_column($jobs, 'source'))));
        $this->assertSame('https://rival1.example/', $jobs[0]['url']);
        $this->assertSame($site->id, $jobs[0]['site_id']);

    }

    public function test_desktop_is_optional(): void
    {
        $site = $this->shop(['lab_competitors' => true, 'lab_competitors_desktop' => true, 'competitors' => ['https://rival.example']]);
        $this->assertSame(['mobile', 'desktop'], array_column($this->queued($site), 'device'));
    }

    public function test_the_setting_is_saved_from_site_settings(): void
    {
        $site = $this->shop();
        $this->actingAs($this->admin());
        $this->put(route('site.update', $site), [
            'name' => 'Shop', 'origin' => 'https://shop.example', 'sample_rate' => 100, 'lab_interval_minutes' => 360,
            'lab_competitors' => true, 'lab_competitors_desktop' => true, 'competitors' => "https://rival.example\n",
        ])->assertSessionHasNoErrors();
        $site->refresh();
        $this->assertTrue($site->lab_competitors);
        $this->assertTrue($site->lab_competitors_desktop);
        $this->get(route('site.settings', $site))->assertInertia(fn (Assert $p) => $p->where('form.lab_competitors', true)->etc());
    }

    public function test_competitor_rows_stay_out_of_the_sites_own_results(): void
    {
        $site = $this->shop(['lab_competitors' => true]);
        $site->update(['lab_budgets' => [['path' => '*', 'device' => '*', 'metric' => 'lcp', 'value' => 3000]]]);
        // The site is steady and within budget. The competitor has fallen apart and would break every rule.
        $this->runs($site, 'https://shop.example/', array_fill(0, 12, 92), 'local');
        $this->runs($site, 'https://rival.example/', [...array_fill(0, 9, 90), 20, 15, 10], 'competitor', lcp: 9000);
        $ch = ClickHouse::make();

        $this->assertSame([], LabRegressions::assess($site, $ch) ? array_values(array_filter(LabRegressions::assess($site, $ch), fn ($r) => $r['status'] === 'alert')) : []);
        $this->assertSame([], LabBudgets::find($site, $ch));
        foreach (LabRegressions::assess($site, $ch) as $r) {
            $this->assertStringContainsString('shop.example', $r['url']);
        }

        $m = new Metrics($ch, $site, new Filters);
        $this->assertSame(['https://shop.example/'], array_values(array_unique(array_column($m->labVsField(), 'url'))));
        $this->assertSame(['https://shop.example/|mobile'], array_keys($m->labScores(30)));
        $this->assertSame([], $m->labHistory('https://rival.example/', 'mobile'));
        $this->assertSame([], $m->labWeights(30)['https://rival.example/|mobile'] ?? []);

        $this->actingAs($this->admin());
        $csv = $this->get(route('site.lab.csv', $site))->assertOk()->streamedContent();
        $this->assertStringContainsString('shop.example', $csv);
        $this->assertStringNotContainsString('rival.example', $csv);
        $this->get(route('site.lab', $site))->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('lab.0.url', 'https://shop.example/')->has('lab', 1)->etc());
        $this->get(route('site', $site))->assertOk();
    }

    public function test_the_comparison_renders(): void
    {
        $site = $this->shop(['lab_competitors' => true]);
        $this->runs($site, 'https://shop.example/', [88, 90, 92], 'local');
        $this->runs($site, 'https://rival.example/', [60, 65], 'competitor', lcp: 4200);
        $this->runs($site, 'https://gone.example/', [70], 'competitor');

        $this->actingAs($this->admin());
        $this->get(route('site.lab', $site))->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('competitorLab.enabled', true)
            ->where('competitorLab.devices', ['mobile'])
            ->where('competitorLab.competitors', ['https://rival.example', 'https://other.example'])
            ->has('competitorLab.rows', 3)
            ->where('competitorLab.rows.0.you', true)
            ->where('competitorLab.rows.0.score', 92)
            ->where('competitorLab.rows.1.origin', 'https://rival.example')
            ->where('competitorLab.rows.1.key', 'c0')
            ->where('competitorLab.rows.1.score', 65)
            ->where('competitorLab.rows.1.lcp', 4200)
            ->where('competitorLab.rows.2.score', null)
            ->has('competitorLab.trend.mobile', 1)
            ->where('competitorLab.trend.mobile.0.you', 92)
            ->where('competitorLab.trend.mobile.0.c0', 65)
            ->etc());
    }
}
