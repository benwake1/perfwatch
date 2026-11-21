<?php

namespace Tests\Feature;

use App\Models\Deploy;
use App\Models\Notice;
use App\Models\Site;
use App\Support\ClickHouse;
use App\Support\Notices;
use App\Support\PageSlowdowns;
use App\Support\PageWeight;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** In-app "worth a look" notices: pages that got heavier in lab tests, or slower for real visitors. */
class NoticesTest extends TestCase
{
    private function site(string $name = 'Shop'): Site
    {
        return Site::create(['name' => $name, 'origin' => 'https://'.strtolower($name).'.example']);
    }

    /** Lab runs of /shoes on mobile, one an hour, newest last; each [bytes, js]. */
    private function weights(Site $site, array $runs): void
    {
        $n = count($runs);
        $values = [];
        foreach ($runs as $i => [$bytes, $js]) {
            $ago = $n - $i;
            $types = json_encode(['html' => 50000, 'js' => $js, 'css' => 40000, 'img' => $bytes - $js - 90000, 'font' => 0, 'media' => 0, 'other' => 0]);
            $values[] = "({$site->id}, now() - INTERVAL $ago HOUR, 'https://shop.example/shoes', '/shoes', 'mobile', 1, 80, 2000, 100, $bytes, 20, '$types', '', '', '', 'local')";
        }
        self::clickhouse('INSERT INTO lab_runs (site_id, run_at, url, path, device, runs, score, lcp, tbt, page_bytes, requests, weight_by_type, lcp_element, opportunities, error, source) VALUES '.implode(', ', $values));
    }

    /** $n views of $path at a fixed LCP over [$fromAgo, $toAgo) hours ago. */
    private function views(Site $site, string $path, int $n, int $fromAgo, int $toAgo, float $lcp): void
    {
        $span = ($fromAgo - $toAgo) * 3600;
        self::clickhouse("
            INSERT INTO pageviews (site_id, pv_id, started_at, received_at, url, path, sample_rate, lcp, inp, cls)
            SELECT {$site->id}, concat('n-', toString(number), '-{$fromAgo}-{$path}'),
                   now() - INTERVAL {$fromAgo} HOUR + INTERVAL intDiv(number * {$span}, {$n}) SECOND, now(),
                   'https://shop.example{$path}', '{$path}', 1, {$lcp}, 100, 0.01
            FROM numbers({$n})
        ");
    }

    private function found(string $value = '100'): array
    {
        return ['k' => ['level' => 'ni', 'title' => 'Something', 'detail' => 'Details', 'href' => '/x', 'value' => (float) $value]];
    }

    public function test_sync_opens_resolves_and_reopens(): void
    {
        $site = $this->site();
        Notices::sync($site, 'page_heavier', $this->found());
        $this->assertSame(1, Notice::open()->count());

        // Still there next hour: the same notice, not a second one.
        Notices::sync($site, 'page_heavier', $this->found('110'));
        $this->assertSame(1, Notice::count());
        $this->assertSame(110.0, Notice::first()->value);

        // Gone: resolved, and another kind is left alone.
        Notices::sync($site, 'page_slower', ['p' => $this->found()['k']]);
        Notices::sync($site, 'page_heavier', []);
        $this->assertNotNull(Notice::where('kind', 'page_heavier')->first()->resolved_at);
        $this->assertSame(1, Notice::open()->count());

        // Back again: open again.
        Notices::sync($site, 'page_heavier', $this->found());
        $this->assertSame(2, Notice::open()->count());
        $this->assertSame([$site->id => 2], Notices::counts());
    }

    public function test_dismissed_comes_back_only_when_clearly_worse(): void
    {
        $site = $this->site();
        Notices::sync($site, 'page_heavier', $this->found('100'));
        $n = Notice::first();

        $this->actingAs($this->viewer())->post(route('notice.dismiss', [$site, $n]))->assertRedirect();
        $this->assertSame(0, Notice::open()->count());
        $this->assertNotNull($n->fresh()->dismissed_by);

        Notices::sync($site, 'page_heavier', $this->found('115'));
        $this->assertSame(0, Notice::open()->count(), 'a little worse stays hidden');
        Notices::sync($site, 'page_heavier', $this->found('125'));
        $this->assertSame(1, Notice::open()->count(), '20% worse than when hidden comes back');
    }

    public function test_dismissing_checks_the_site(): void
    {
        $a = $this->site('Shop');
        $b = $this->site('Other');
        Notices::sync($a, 'page_heavier', $this->found());

        $this->actingAs($this->viewer())->post(route('notice.dismiss', [$b, Notice::first()]))->assertNotFound();
        $this->assertSame(1, Notice::open()->count());
    }

    public function test_weight_rule(): void
    {
        $run = fn ($bytes, $js = 0) => ['at' => 0, 'bytes' => $bytes, 'types' => ['js' => $js, 'img' => $bytes - $js]];
        $base = array_fill(0, 10, $run(1_000_000, 300_000));

        $f = PageWeight::judge(array_fill(0, 3, $run(2_000_000, 1_300_000)), $base, 3, 10);
        $this->assertEqualsWithDelta(1.0, $f['change'], 0.001);
        $this->assertSame('js', $f['grew'][0]['type']);

        // 20% heavier, or 250 KB on a tiny page: not enough.
        $this->assertNull(PageWeight::judge(array_fill(0, 3, $run(1_200_000)), $base, 3, 10));
        $this->assertNull(PageWeight::judge(array_fill(0, 3, $run(400_000)), array_fill(0, 10, $run(300_000)), 3, 10));
        // One heavy run among normal ones doesn't move the median.
        $this->assertNull(PageWeight::judge([$run(3_000_000), $run(1_000_000), $run(1_000_000)], $base, 3, 10));
        // Not enough history.
        $this->assertNull(PageWeight::judge(array_fill(0, 3, $run(2_000_000)), [$run(1_000_000)], 3, 10));
    }

    public function test_heavier_page_becomes_a_notice_with_its_release(): void
    {
        $site = $this->site();
        $this->weights($site, array_merge(array_fill(0, 10, [1_000_000, 300_000]), array_fill(0, 3, [2_200_000, 1_500_000])));
        Deploy::create(['site_id' => $site->id, 'kind' => 'release', 'release' => 'v42', 'deployed_at' => now()->subHours(3)->subMinutes(30)]);

        $this->artisan('perf:notices')->assertSuccessful();

        $n = Notice::open()->sole();
        $this->assertSame('page_heavier', $n->kind);
        $this->assertSame('poor', $n->level);
        $this->assertStringContainsString('/shoes on mobile got heavier', $n->title);
        $this->assertStringContainsString('JavaScript +', $n->detail);
        $this->assertStringContainsString('release v42', $n->detail);
        $this->assertStringEndsWith('?show=weight#lab-mobile-shoes', $n->href);

        // The chart data for the Lab page.
        $this->actingAs($this->admin())->get(route('site.lab', $site))->assertInertia(fn (Assert $p) => $p
            ->where('weights', fn ($w) => count($w['https://shop.example/shoes|mobile']) === 13)->etc());
    }

    public function test_page_slowdown_rule_and_notice(): void
    {
        $this->assertNull(PageSlowdowns::judge('lcp', 3200, 40, 2400, 500), 'too few views');
        $this->assertNull(PageSlowdowns::judge('lcp', 2450, 100, 1800, 500), 'still good');
        $this->assertSame('ni', PageSlowdowns::judge('lcp', 3200, 100, 2400, 500)['rating']);

        $site = $this->site();
        $this->views($site, '/slow', 100, 24, 0, 3500);
        $this->views($site, '/slow', 400, 8 * 24, 24, 2200);
        $this->views($site, '/fine', 100, 24, 0, 1800);
        $this->views($site, '/fine', 400, 8 * 24, 24, 1800);

        $found = PageSlowdowns::find($site, ClickHouse::make());
        $this->assertCount(1, $found);
        $n = array_values($found)[0];
        $this->assertStringStartsWith('/slow got slower: LCP', $n['title']);
        $this->assertStringContainsString('path=%2Fslow', $n['href']);

        $this->artisan('perf:notices')->assertSuccessful();
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('site.pages', $site))->assertInertia(fn (Assert $p) => $p
            ->has('slower./slow', 1)->missing('slower./fine')->has('previous')->where('noticeCount', 1)->etc());
        $this->get(route('site', $site))->assertOk()->assertInertia(fn (Assert $p) => $p->has('notices', 1)->etc());
        $this->site('Another'); // with one site, the list redirects to it
        $this->get(route('sites'))->assertInertia(fn (Assert $p) => $p->where('sites.0.notices', 0)->where('sites.1.notices', 1)->etc());
    }
}
