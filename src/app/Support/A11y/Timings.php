<?php

namespace App\Support\A11y;

use App\Support\ClickHouse;

/**
 * Where accessibility scans spend their time, across every site: each page
 * scan's total time, and each check's time from what the worker records in
 * `signals.steps`. For the System status page and `a11y:timings`.
 */
class Timings
{
    /** The worker gives each check this long (STEP_MS in lab-worker/a11y.js); a step at or near it ran out of time. */
    public const STEP_LIMIT_MS = 20000;

    /**
     * Pages by device and tier: how many, p50 and p90 seconds, how many errored.
     *
     * @return list<array{device: string, tier: string, pages: int, p50: float, p90: float, errors: int}>
     */
    public static function pages(ClickHouse $ch, int $days = 7): array
    {
        return array_map(fn ($r) => [
            'device' => $r['device'], 'tier' => $r['tier'] !== '' ? $r['tier'] : 'untyped',
            'pages' => (int) $r['pages'], 'p50' => (float) $r['p50'], 'p90' => (float) $r['p90'], 'errors' => (int) $r['errors'],
        ], $ch->select(
            "SELECT device, JSONExtractString(signals, 'tier') AS tier, count() AS pages,
                round(quantile(0.5)(ms) / 1000, 1) AS p50, round(quantile(0.9)(ms) / 1000, 1) AS p90, countIf(error != '') AS errors
             FROM a11y_scans WHERE run_at > now() - INTERVAL {days:UInt32} DAY
             GROUP BY device, tier ORDER BY device, tier",
            ['days' => $days]));
    }

    /**
     * Checks by device, slowest first on average: how many pages ran it,
     * average and p90 seconds, and how many times it ran out of time.
     *
     * @return list<array{device: string, step: string, runs: int, avg: float, p90: float, timedOut: int}>
     */
    public static function steps(ClickHouse $ch, int $days = 7): array
    {
        return array_map(fn ($r) => [
            'device' => $r['device'], 'step' => $r['step'], 'runs' => (int) $r['runs'],
            'avg' => (float) $r['avg'], 'p90' => (float) $r['p90'], 'timedOut' => (int) $r['timed_out'],
        ], $ch->select(
            "SELECT device, kv.1 AS step, count() AS runs, round(avg(kv.2) / 1000, 1) AS avg,
                round(quantile(0.9)(kv.2) / 1000, 1) AS p90, countIf(kv.2 >= {limit:UInt32}) AS timed_out
             FROM a11y_scans ARRAY JOIN JSONExtractKeysAndValues(signals, 'steps', 'UInt32') AS kv
             WHERE run_at > now() - INTERVAL {days:UInt32} DAY
             GROUP BY device, step ORDER BY device, avg DESC",
            // A little under the limit: the worker's timer and the step's own clock differ by a few ms.
            ['days' => $days, 'limit' => self::STEP_LIMIT_MS - 100]));
    }
}
