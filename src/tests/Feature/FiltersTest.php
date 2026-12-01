<?php

namespace Tests\Feature;

use App\Support\Filters;
use Illuminate\Http\Request;
use Tests\TestCase;

class FiltersTest extends TestCase
{
    private function filters(array $query): Filters
    {
        return Filters::fromRequest(Request::create('/x', 'GET', $query));
    }

    public function test_defaults_to_seven_days(): void
    {
        $f = $this->filters([]);
        $this->assertSame('7d', $f->range);
        $this->assertSame(168, $f->hours);
        $this->assertFalse($f->isWindow());
        $this->assertSame(1440, $f->bucketMinutes());
    }

    public function test_old_days_links_still_work(): void
    {
        $this->assertSame('24h', $this->filters(['days' => 1])->range);
        $this->assertSame('28d', $this->filters(['days' => 28])->range);
        $this->assertSame('3d', $this->filters(['days' => 3])->range);
        $this->assertSame('30d', $this->filters(['days' => 30])->range);
    }

    public function test_every_range_has_hours_and_a_bucket_that_suits_it(): void
    {
        $expect = [
            '1h' => [1, 5, 13], '2h' => [2, 5, 25], '6h' => [6, 15, 25], '12h' => [12, 30, 25], '24h' => [24, 60, 25],
            '3d' => [72, 180, 25], '7d' => [168, 1440, 8], '14d' => [336, 1440, 15], '28d' => [672, 1440, 29],
            '30d' => [720, 1440, 31], '90d' => [2160, 1440, 91],
        ];
        $this->assertSame(array_keys($expect), array_keys(Filters::RANGES));
        foreach ($expect as $range => [$hours, $bucket, $slots]) {
            $f = $this->filters(['range' => $range]);
            $this->assertSame($range, $f->range);
            $this->assertSame($hours, $f->hours, $range);
            $this->assertSame($bucket, $f->bucketMinutes(), $range);
            $this->assertCount($slots, $f->bucketLabels(), $range);
            // Every slot size divides a day, so slots start at midnight UTC.
            $this->assertSame(0, 1440 % $bucket, $range);
        }
    }

    public function test_three_hour_slots_start_on_the_hour_and_the_dropdown_lists_every_range(): void
    {
        $labels = $this->filters(['range' => '3d'])->bucketLabels();
        foreach ($labels as $l) {
            $this->assertMatchesRegularExpression('/ (00|03|06|09|12|15|18|21):00$/', $l);
        }
        $props = $this->filters(['range' => '14d'])->props([]);
        $this->assertSame('14d', $props['range']);
        $this->assertSame('Last 14 days', $props['label']);
        $this->assertSame(array_keys(Filters::RANGES), array_column($props['ranges'], 'value'));
        $this->assertContains(['value' => '3d', 'label' => 'Last 3 days'], $props['ranges']);
    }

    public function test_a_two_day_window_uses_three_hour_slots(): void
    {
        $f = $this->filters(['from' => '2026-11-10T00:00', 'to' => '2026-11-12T00:00']);
        $this->assertSame(180, $f->bucketMinutes());
        $this->assertCount(16, $f->bucketLabels());
    }

    public function test_unknown_range_falls_back(): void
    {
        $this->assertSame('7d', $this->filters(['range' => '5y'])->range);
    }

    public function test_drill_down_window(): void
    {
        $f = $this->filters(['from' => '2026-11-10T14:00', 'to' => '2026-11-10T15:00']);
        $this->assertTrue($f->isWindow());
        $this->assertSame(1, $f->hours);
        $this->assertSame(5, $f->bucketMinutes());
        $this->assertSame('10 Nov 14:00 to 15:00 UTC', $f->rangeLabel());
        $this->assertCount(12, $f->bucketLabels());
        $this->assertSame('2026-11-10 13:00:00', $f->params(1)['pfrom']);
    }

    public function test_window_ending_at_midnight_reads_24_00(): void
    {
        $f = $this->filters(['from' => '2026-11-10T00:00', 'to' => '2026-11-11T00:00']);
        $this->assertSame('10 Nov 00:00 to 24:00 UTC', $f->rangeLabel());
        $this->assertCount(24, $f->bucketLabels());
    }

    public function test_bad_windows_are_ignored(): void
    {
        $this->assertFalse($this->filters(['from' => '2026-11-10T15:00', 'to' => '2026-11-10T14:00'])->isWindow());
        $this->assertFalse($this->filters(['from' => '2025-01-01T00:00', 'to' => '2025-06-01T00:00'])->isWindow()); // over 90 days
        $this->assertFalse($this->filters(['from' => 'nonsense', 'to' => 'also'])->isWindow());
        $this->assertFalse($this->filters(['from' => gmdate('Y-m-d\TH:i', time() + 7200), 'to' => gmdate('Y-m-d\TH:i', time() + 9000)])->isWindow());
    }

    public function test_picking_a_range_leaves_the_window(): void
    {
        $f = $this->filters(['from' => '2026-11-10T14:00', 'to' => '2026-11-10T15:00', 'device' => 'mobile']);
        $this->assertSame(['device' => 'mobile', 'from' => '2026-11-10T14:00', 'to' => '2026-11-10T15:00'], $f->query());
        $this->assertSame(['range' => '24h', 'device' => 'mobile'], $f->query(['range' => '24h']));
        $this->assertSame(['from' => '2026-11-10T14:00', 'to' => '2026-11-10T15:00'], $f->query(['device' => null]));
    }

    public function test_only_known_dimensions_become_filters(): void
    {
        $f = $this->filters(['device' => 'mobile', 'evil' => 'x', 'type' => '']);
        $this->assertSame(['device' => 'mobile'], $f->active);
        $this->assertStringContainsString('device = {f_device:String}', $f->where());
    }

    public function test_bucket_labels_cover_the_range(): void
    {
        $this->assertCount(8, $this->filters([])->bucketLabels()); // 7 days + today
        $this->assertCount(15, $this->filters(['range' => '14d'])->bucketLabels());
        $this->assertCount(25, $this->filters(['range' => '24h'])->bucketLabels());
        $this->assertCount(13, $this->filters(['range' => '1h'])->bucketLabels());
    }
}
