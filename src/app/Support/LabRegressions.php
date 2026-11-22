<?php

namespace App\Support;

use App\Models\Site;

/**
 * Lab results that have clearly got worse, for sites too quiet for the
 * real-visitor alerts. For each URL, device and source (our worker or
 * PageSpeed Insights, which aren't comparable), the median of the last few
 * runs against the median of the runs before: one slow run never alerts.
 *
 * Score alerts on a drop in points; LCP and TBT on the same "worse by a share
 * and by an amount, and no longer good" rule as real visitors.
 */
class LabRegressions
{
    public const METRICS = ['score', 'lcp', 'tbt'];

    /** Lighthouse's mobile TBT bands: good up to 200 ms, poor above 600 ms. */
    public const TBT = [200, 600];

    /** A score this high is fine however far it fell. */
    public const GOOD_SCORE = 90;

    /** A URL whose last run is older than this has stopped being tested. */
    private const FRESH = 2 * 86400;

    /**
     * Every metric of every series that has enough runs.
     *
     * @return list<array{key: string, url: string, path: string, device: string, source: string, metric: string, status: string, before: float, after: float, change: float, rating: string, why: ?string}>
     */
    public static function assess(Site $site, ClickHouse $ch, ?int $now = null): array
    {
        $now ??= time();
        $recentN = max(1, (int) config('perf.alerts.lab.recent_runs'));
        $baseN = max(1, (int) config('perf.alerts.lab.baseline_runs'));

        // Newest first per series; only successful runs, last 30 days.
        $n = $recentN + $baseN;
        $newest = fn (string $col) => "arrayMap(t -> t.2, arraySlice(arrayReverseSort(t -> t.1, groupArray((run_at, $col))), 1, $n))";
        $rows = $ch->select("
            SELECT url, any(path) AS path, device, source, toUnixTimestamp(max(run_at)) AS last,
                   {$newest('score')} AS scores, {$newest('lcp')} AS lcps, {$newest('tbt')} AS tbts
            FROM lab_runs
            WHERE site_id = {site:UInt32} AND source != 'competitor' AND error = '' AND score IS NOT NULL
              AND run_at >= toDateTime({from:UInt32}) AND run_at <= toDateTime({to:UInt32})
              AND (source = 'psi' OR throttling = {method:String})
            GROUP BY url, device, source
        ", ['site' => $site->id, 'from' => $now - 30 * 86400, 'to' => $now, 'method' => LabThrottling::current()]);

        $out = [];
        foreach ($rows as $r) {
            if ($now - (int) $r['last'] > self::FRESH) {
                continue;
            }
            $series = ['key' => md5($r['source'].'|'.$r['device'].'|'.$r['url']), 'url' => $r['url'], 'path' => $r['path'] ?: '/',
                'device' => $r['device'], 'source' => $r['source']];
            foreach (['score' => 'scores', 'lcp' => 'lcps', 'tbt' => 'tbts'] as $m => $col) {
                $values = array_values(array_filter($r[$col], fn ($v) => $v !== null));
                $v = self::verdict($m, array_slice($values, 0, $recentN), array_slice($values, $recentN), $recentN, $baseN);
                if ($v) {
                    $out[] = $series + $v;
                }
            }
        }

        return $out;
    }

    /**
     * $recent and $baseline are newest-first values. Needs a full set of
     * recent runs and at least half the baseline.
     */
    public static function verdict(string $m, array $recent, array $baseline, int $recentN, int $baseN): ?array
    {
        if (count($recent) < $recentN || count($baseline) < max(2, (int) ceil($baseN / 2))) {
            return null;
        }
        $after = self::median($recent);
        $before = self::median($baseline);
        $near = (float) config('perf.alerts.near_change');

        if ($m === 'score') {
            $drop = $before - $after;
            $need = (float) config('perf.alerts.lab.score_drop');
            $rating = $after >= self::GOOD_SCORE ? 'good' : ($after >= 50 ? 'ni' : 'poor');
            $base = ['metric' => $m, 'before' => $before, 'after' => $after, 'change' => $before > 0 ? -$drop / $before : 0.0, 'rating' => $rating];
            if ($drop < $need / 2) {
                return $base + ['status' => 'ok', 'why' => null];
            }
            $why = match (true) {
                $drop < $need => 'down '.round($drop).' points (alerts at '.round($need).')',
                $rating === 'good' => 'still good',
                default => null,
            };

            return $base + ['status' => $why === null ? 'alert' : 'near', 'why' => $why];
        }

        $change = $before > 0 ? $after / $before - 1 : 0.0;
        $rating = self::rating($m, $after);
        $base = ['metric' => $m, 'before' => $before, 'after' => $after, 'change' => $change, 'rating' => $rating];
        if ($before <= 0 || $change < $near) {
            return $base + ['status' => 'ok', 'why' => null];
        }
        $minChange = (float) config('perf.alerts.min_change');
        $minAbs = (float) config("perf.alerts.lab.min_absolute.$m");
        $why = match (true) {
            $change < $minChange => round($change * 100).'% worse (alerts at '.round($minChange * 100).'%)',
            $after - $before < $minAbs => 'only '.number_format($after - $before).' ms worse (alerts at '.number_format($minAbs).' ms)',
            $rating === 'good' => 'still good',
            default => null,
        };

        return $base + ['status' => $why === null ? 'alert' : 'near', 'why' => $why];
    }

    public static function rating(string $m, float $v): string
    {
        [$good, $poor] = $m === 'tbt' ? self::TBT : config("perf.thresholds.$m");

        return $v <= $good ? 'good' : ($v <= $poor ? 'ni' : 'poor');
    }

    public static function median(array $xs): float
    {
        sort($xs);
        $n = count($xs);

        return $n % 2 ? (float) $xs[intdiv($n, 2)] : ($xs[$n / 2 - 1] + $xs[$n / 2]) / 2;
    }

    /** "Score 92 → 71", "TBT 150 ms → 900 ms". */
    public static function describe(array $a): string
    {
        return $a['metric'] === 'score'
            ? 'score '.round($a['before']).' → '.round($a['after'])
            : Fmt::LABELS[$a['metric']].' '.Fmt::value($a['metric'], $a['before']).' → '.Fmt::value($a['metric'], $a['after']);
    }

    /** "/checkout on mobile" (plus "(PageSpeed Insights)" for PSI runs). */
    public static function where(array $a): string
    {
        return $a['path'].' on '.$a['device'].($a['source'] === 'psi' ? ' (PageSpeed Insights)' : '');
    }
}
