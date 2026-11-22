<?php

namespace Tests\Feature;

use App\Models\Site;
use App\Support\BeaconRow;
use App\Support\ClickHouse;
use App\Support\Filters;
use Illuminate\Http\Request;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Custom timings and dimensions: from the beacon to the filter bar. */
class CustomTimingsTest extends TestCase
{
    private const SITE = ['id' => 1, 'host' => 'shop.example', 'templates' => []];

    private function row(array $extra = [], array $site = self::SITE): array
    {
        return BeaconRow::build($extra + ['pv' => 'pv-'.uniqid(), 'url' => 'https://shop.example/p', 'lcp' => 1500], $site, 'GB', '');
    }

    public function test_timings_are_cleaned_and_capped(): void
    {
        $ct = ['Search Box' => 143.6, 'checkout.address' => 412, 'bad' => -5, 'huge' => 120001, 'nan' => 'x', 'ok_max' => 120000, 'ünï' => 5,
            str_repeat('a', 60) => 1];
        for ($i = 0; $i < 20; $i++) {
            $ct["extra$i"] = $i;
        }
        $t = BeaconRow::customTimings($ct);

        $this->assertSame(144, $t['search_box']);
        $this->assertSame(412, $t['checkout.address']);
        $this->assertSame(120000, $t['ok_max']);
        $this->assertArrayNotHasKey('bad', $t);
        $this->assertArrayNotHasKey('huge', $t);
        $this->assertArrayNotHasKey('nan', $t);
        $this->assertCount(BeaconRow::MAX_CUSTOM_TIMINGS, $t);
        foreach (array_keys($t) as $name) {
            $this->assertMatchesRegularExpression('/^[a-z0-9_.-]{1,40}$/', (string) $name);
        }
        $this->assertSame([], BeaconRow::customTimings('nope'));
    }

    public function test_dimensions_are_cleaned_and_capped(): void
    {
        $d = BeaconRow::customDims(['Plan' => ' Pro ', 'a b' => 'x', 'long' => str_repeat('é', 300), 'empty' => '', 'obj' => ['x'], "k';DROP" => "v\n\x07w"]
            + ['d1' => '1', 'd2' => '2', 'd3' => '3']);

        $this->assertSame('Pro', $d['plan']);
        $this->assertSame('x', $d['a_b']);
        $this->assertSame(100, mb_strlen($d['long']));
        $this->assertArrayNotHasKey('empty', $d);
        $this->assertArrayNotHasKey('obj', $d);
        $this->assertCount(BeaconRow::MAX_CUSTOM_DIMS, $d);
        foreach (array_keys($d) as $key) {
            $this->assertMatchesRegularExpression('/^[a-z0-9_-]{1,32}$/', (string) $key);
        }
        $this->assertSame('v  w', BeaconRow::customDims(['k' => "v\n\x07w"])['k']);
    }

    public function test_row_only_carries_the_maps_when_there_is_something_in_them(): void
    {
        $none = $this->row();
        $this->assertArrayNotHasKey('custom_timings', $none);
        $this->assertArrayNotHasKey('custom_dims', $none);
        $this->assertArrayNotHasKey('custom_timings', $this->row(['ct' => ['x' => 'bad'], 'cd' => 'nope']));

        $row = $this->row(['ct' => ['search' => 120], 'cd' => ['plan' => 'pro']]);
        $this->assertSame(['search' => 120], $row['custom_timings']);
        $this->assertSame(['plan' => 'pro'], $row['custom_dims']);
    }

    private function seedViews(Site $site): void
    {
        $siteRow = ['id' => $site->id, 'host' => 'shop.example', 'templates' => []];
        $rows = [];
        foreach ([['pro', 200], ['pro', 300], ['pro', 400], ['free', 900], ['free', 1100], ['', 500]] as $i => [$plan, $ms]) {
            $rows[] = $this->row(['pv' => "pv$i", 'ct' => ['search' => $ms] + ($i < 3 ? ['other' => 5] : []), 'cd' => $plan === '' ? [] : ['plan' => $plan] + ($i < 3 ? ['ab' => 'b'] : []), 'lcp' => $ms * 3], $siteRow);
        }
        $rows[] = $this->row(['pv' => 'plain'], $siteRow);
        ClickHouse::make()->insert('pageviews', $rows);
    }

    public function test_custom_page_lists_timings_and_splits_by_dimension(): void
    {
        $site = Site::create(['name' => 'Shop', 'origin' => 'https://shop.example']);
        $this->seedViews($site);
        $this->actingAs($this->viewer());

        $this->get(route('site.custom', $site))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Custom')
            ->where('routes.custom', route('site.custom', $site, false))
            ->where('timing', 'search')
            ->where('by', 'plan')
            ->where('timings.0.name', 'search')->where('timings.0.views', fn ($v) => (int) $v === 6)
            ->where('timings.0.median', fn ($v) => $v >= 300 && $v <= 500)
            ->where('timings.1.name', 'other')
            ->where('dimensions.0.key', 'plan')->where('dimensions.1.key', 'ab')
            ->has('trend')
            ->where('breakdown.0.value', 'pro')->where('breakdown.1.value', 'free')
            ->where('filters.options', fn ($o) => collect($o)->has('dim.plan') && collect($o['dim.plan'])->contains('pro')));

        // Another timing and dimension; unknown names fall back to the busiest.
        $this->get(route('site.custom', $site).'?timing=other&by=ab')->assertInertia(fn (Assert $page) => $page
            ->where('timing', 'other')->where('by', 'ab')->where('breakdown.0.value', 'b'));
        $this->get(route('site.custom', $site).'?timing=nope&by=zzz')->assertInertia(fn (Assert $page) => $page->where('timing', 'search'));
    }

    public function test_custom_page_renders_with_no_data(): void
    {
        $site = Site::create(['name' => 'Empty', 'origin' => 'https://shop.example']);
        $this->actingAs($this->viewer());

        $this->get(route('site.custom', $site))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Custom')
            ->where('timings', [])->where('dimensions', [])->where('timing', '')->where('breakdown', []));
        $this->get(route('site.install', $site))->assertOk();
    }

    public function test_any_dashboard_can_be_filtered_by_a_dimension(): void
    {
        $site = Site::create(['name' => 'Shop', 'origin' => 'https://shop.example']);
        $this->seedViews($site);
        $this->actingAs($this->viewer());

        $this->get(route('site', $site).'?dim.plan=pro')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('summary.views', fn ($v) => (int) $v === 3)
            ->where('filters.active', ['dim.plan' => 'pro'])
            ->where('filters.labels', fn ($l) => collect($l)->get('dim.plan') === 'plan'));
        $this->get(route('site.metric', [$site, 'lcp']).'?dim.plan=free&dim.ab=b')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('summary.views', fn ($v) => (int) $v === 0));
        $this->get(route('site.metric', [$site, 'lcp']).'?dim.plan=pro&dim.ab=b')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('summary.views', fn ($v) => (int) $v === 3));
        $this->get(route('site.custom', $site).'?dim.plan=pro')->assertInertia(fn (Assert $page) => $page
            ->where('timings.0.views', fn ($v) => (int) $v === 3));
        $this->get(route('site', $site).'?dim.plan='.urlencode("x' OR 1=1 --"))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('summary.views', fn ($v) => (int) $v === 0));
        foreach (['site.pages', 'site.third', 'site.cache', 'site.errors', 'site.conversions'] as $route) {
            $this->get(route($route, $site).'?dim.plan=pro')->assertOk();
        }
    }

    public function test_dimension_filters_are_bound_parameters(): void
    {
        $evil = "x'; DROP TABLE pageviews; --";
        $f = Filters::fromRequest(Request::create('/x?'.http_build_query(['dim.plan' => $evil, 'device' => 'mobile']), 'GET'));

        $this->assertSame(['plan' => $evil], $f->dims());
        $sql = $f->dimensionSql();
        $this->assertStringContainsString('custom_dims[{fdk_0:String}] = {fdv_0:String}', $sql);
        $this->assertStringNotContainsString('DROP', $sql.$f->where().$f->previousWhere());
        $p = $f->params(1);
        $this->assertSame(['plan', $evil], [$p['fdk_0'], $p['fdv_0']]);
        $this->assertSame('mobile', $p['f_device']);
        $this->assertSame(['device' => 'mobile', 'dim.plan' => $evil], $f->query());
    }

    public function test_dimension_keys_cannot_inject_and_are_limited(): void
    {
        $qs = 'dim.a=1&dim.'.rawurlencode("b' OR 1=1").'=2&dim.'.str_repeat('k', 40).'=3&dim.=4&dim.UPPER=5&dim.c-d_e=6&dim.f=7&dim.g=8&dim.h=9';
        $f = Filters::fromRequest(Request::create('/x?'.$qs, 'GET'));

        $this->assertSame(['a' => '1', 'c-d_e' => '6', 'f' => '7'], $f->dims()); // invalid keys dropped, at most three
        $this->assertCount(Filters::MAX_DIM_FILTERS, $f->dims());
        $this->assertSame(3, substr_count($f->dimensionSql(), 'custom_dims['));
        $this->assertStringNotContainsString("'", $f->dimensionSql());
        // A built-in filter isn't affected by a dimension with the same name.
        $g = Filters::fromRequest(Request::create('/x?dim.device=a', 'GET'));
        $this->assertSame(['dim.device' => 'a'], $g->active);
        $this->assertStringNotContainsString(' device = ', $g->dimensionSql());
        $this->assertSame(100, mb_strlen(Filters::fromRequest(Request::create('/x?dim.a='.str_repeat('v', 300), 'GET'))->dims()['a']));
    }

    public function test_flush_stores_the_maps(): void
    {
        $site = Site::create(['name' => 'Shop', 'origin' => 'https://shop.example']);
        $this->seedViews($site);

        $this->assertSame("200\tpro\n", self::clickhouse("SELECT custom_timings['search'], custom_dims['plan'] FROM pageviews WHERE pv_id = 'pv0' FORMAT TSV"));
        $this->assertSame("0\t\n", self::clickhouse("SELECT custom_timings['search'], custom_dims['plan'] FROM pageviews WHERE pv_id = 'plain' FORMAT TSV"));
    }
}
