<?php

namespace App\Support;

use App\Models\Deploy;
use App\Models\Site;

/**
 * Tested pages that got clearly heavier: the median page weight of the last
 * few lab runs against the median of the runs before, per URL and device.
 * Weight barely varies between runs, so this is a clean signal, and a jump
 * usually comes before a slowdown. Says which type of file grew, and the
 * release that went out around then.
 */
class PageWeight
{
    public const LABELS = ['html' => 'HTML', 'js' => 'JavaScript', 'css' => 'CSS', 'img' => 'Images', 'font' => 'Fonts', 'media' => 'Video and audio', 'other' => 'Other files'];

    /** A URL whose last run is older than this has stopped being tested. */
    private const FRESH = 2 * 86400;

    /**
     * Notices for Notices::sync, keyed by a stable key.
     *
     * @return array<string, array{level: string, title: string, detail: string, href: string, value: float, data: array}>
     */
    public static function find(Site $site, ClickHouse $ch, ?int $now = null): array
    {
        $now ??= time();
        $recentN = max(1, (int) config('perf.alerts.lab.recent_runs'));
        $baseN = max(1, (int) config('perf.alerts.lab.baseline_runs'));
        $n = $recentN + $baseN;

        $rows = $ch->select("
            SELECT url, any(path) AS path, device,
                   arraySlice(arrayReverseSort(t -> t.1, groupArray((toUnixTimestamp(run_at), page_bytes, weight_by_type))), 1, $n) AS runs
            FROM lab_runs
            WHERE site_id = {site:UInt32} AND source = 'local' AND error = '' AND page_bytes IS NOT NULL
              AND run_at >= toDateTime({from:UInt32}) AND run_at <= toDateTime({to:UInt32})
            GROUP BY url, device
        ", ['site' => $site->id, 'from' => $now - 30 * 86400, 'to' => $now]);

        $out = [];
        foreach ($rows as $r) {
            // [at, bytes, json] newest first.
            $runs = array_map(fn ($x) => ['at' => (int) $x[0], 'bytes' => (float) $x[1], 'types' => json_decode($x[2] ?: 'null', true)], $r['runs']);
            if (! $runs || $now - $runs[0]['at'] > self::FRESH) {
                continue;
            }
            $f = self::judge(array_slice($runs, 0, $recentN), array_slice($runs, $recentN), $recentN, $baseN);
            if (! $f) {
                continue;
            }
            $path = $r['path'] ?: '/';
            $release = self::release($site, $f['since'], $f['before_at']);
            $grew = array_map(fn ($g) => self::LABELS[$g['type']].' +'.self::size($g['bytes']), $f['grew']);
            $out[md5($r['device'].'|'.$r['url'])] = [
                'level' => $f['change'] >= 0.5 ? 'poor' : 'ni',
                'title' => "$path on {$r['device']} got heavier: ".self::size($f['before']).' → '.self::size($f['after']),
                'detail' => ($grew ? implode(', ', $grew).'. ' : '').round($f['change'] * 100).'% more to download'
                    .($release ? ', around release '.$release : '').'. Middle of the last '.$recentN.' lab tests against the ones before.',
                'href' => route('site.lab', $site, false).'?show=weight#'.self::anchor($r['device'], $path),
                'value' => $f['after'],
                'data' => ['url' => $r['url'], 'device' => $r['device'], 'before' => $f['before'], 'after' => $f['after'], 'grew' => $f['grew']],
            ];
        }

        return $out;
    }

    /**
     * $recent and $baseline are newest-first runs [{at, bytes, types}]. Null
     * unless clearly heavier.
     */
    public static function judge(array $recent, array $baseline, int $recentN, int $baseN): ?array
    {
        if (count($recent) < $recentN || count($baseline) < max(2, (int) ceil($baseN / 2))) {
            return null;
        }
        $after = LabRegressions::median(array_column($recent, 'bytes'));
        $before = LabRegressions::median(array_column($baseline, 'bytes'));
        if ($before <= 0) {
            return null;
        }
        $change = $after / $before - 1;
        if ($change < (float) config('perf.notices.weight_change') || $after - $before < (int) config('perf.notices.weight_min_bytes')) {
            return null;
        }

        // Which types grew, where both sides have the split: the biggest first, ignoring crumbs.
        $grew = [];
        $typesAfter = array_filter(array_column($recent, 'types'), 'is_array');
        $typesBefore = array_filter(array_column($baseline, 'types'), 'is_array');
        if ($typesAfter && $typesBefore) {
            foreach (array_keys(self::LABELS) as $t) {
                $d = LabRegressions::median(array_map(fn ($x) => (float) ($x[$t] ?? 0), $typesAfter))
                    - LabRegressions::median(array_map(fn ($x) => (float) ($x[$t] ?? 0), $typesBefore));
                if ($d >= 50 * 1024 || $d >= 0.2 * ($after - $before)) {
                    $grew[] = ['type' => $t, 'bytes' => $d];
                }
            }
            usort($grew, fn ($a, $b) => $b['bytes'] <=> $a['bytes']);
            $grew = array_slice($grew, 0, 3);
        }

        return ['before' => $before, 'after' => $after, 'change' => $change, 'grew' => $grew,
            'since' => end($recent)['at'], 'before_at' => $baseline[0]['at']];
    }

    /** "1.24 MB", "380 KB". */
    public static function size(float $b): string
    {
        return $b >= 1048576 ? number_format($b / 1048576, 2).' MB' : number_format($b / 1024).' KB';
    }

    /** The id of a page's card on the Lab page (same as the frontend's labAnchor). */
    public static function anchor(string $device, string $path): string
    {
        return 'lab-'.$device.'-'.trim(preg_replace('/[^a-z0-9]+/i', '-', $path), '-');
    }

    /** A release between the last normal run and the first heavy one (with an hour's slack). */
    private static function release(Site $site, int $heavySince, int $lastNormal): ?string
    {
        return Deploy::where('site_id', $site->id)->where('kind', 'release')
            ->whereBetween('deployed_at', [gmdate('Y-m-d H:i:s', $lastNormal - 3600), gmdate('Y-m-d H:i:s', $heavySince)])
            ->orderByDesc('deployed_at')->value('release');
    }
}
