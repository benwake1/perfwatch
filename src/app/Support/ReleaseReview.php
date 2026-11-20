<?php

namespace App\Support;

/**
 * Did a release make things better or worse? Compares the week before a
 * marker with the week after (stopping at the markers either side) and calls
 * each metric only when the change is both big enough to matter and unlikely
 * to be noise. Pure PHP, so it can be tested on its own.
 */
class ReleaseReview
{
    /** Hours either side of a marker. A full week evens out weekday and weekend traffic. */
    public const HOURS = 168;

    /** Measurements needed on each side before a metric gets a verdict. */
    public const MIN_SAMPLES = 100;

    /** p75 must move at least this much (relative) to count. */
    public const MIN_CHANGE = 0.05;

    /** CLS is unitless and often near zero, so it needs an absolute move too. */
    public const MIN_CLS_CHANGE = 0.01;

    /**
     * Two-proportion z-score on the share of good measurements. Each marker
     * runs several tests at once, so the bar is higher than the usual 1.96 to
     * keep false alarms rare: 2.5 for the four site-wide metrics (about 99%
     * per test), 3.0 for the page-type checks, which run up to ~30 tests.
     */
    public const Z = 2.5;

    public const TYPE_Z = 3.0;

    /** A page type must move further than the whole site to be flagged. */
    public const TYPE_MIN_CHANGE = 0.10;

    public const METRICS = ['lcp', 'inp', 'cls', 'ttfb'];

    /**
     * Verdict per metric: 'worse', 'better', 'same' or 'collecting'.
     *
     * @param  array  $before  rating columns for the before side (p75, _n, _good)
     * @param  array  $after  the same for after
     */
    public static function metrics(array $before, array $after, array $metrics = self::METRICS, bool $type = false): array
    {
        $out = [];
        foreach ($metrics as $m) {
            $out[$m] = self::metric($m, $before, $after, $type);
        }

        return $out;
    }

    /** $type: use the stricter page-type thresholds. */
    public static function metric(string $m, array $before, array $after, bool $type = false): array
    {
        [$minChange, $minZ] = $type ? [self::TYPE_MIN_CHANGE, self::TYPE_Z] : [self::MIN_CHANGE, self::Z];
        $nb = (int) ($before["{$m}_n"] ?? 0);
        $na = (int) ($after["{$m}_n"] ?? 0);
        $pb = isset($before[$m]) ? (float) $before[$m] : null;
        $pa = isset($after[$m]) ? (float) $after[$m] : null;
        $gb = $nb ? (int) ($before["{$m}_good"] ?? 0) / $nb : null;
        $ga = $na ? (int) ($after["{$m}_good"] ?? 0) / $na : null;
        $base = ['before' => $pb, 'after' => $pa, 'n_before' => $nb, 'n_after' => $na,
            'good_before' => $gb === null ? null : round($gb * 100, 1), 'good_after' => $ga === null ? null : round($ga * 100, 1)];

        if ($nb < self::MIN_SAMPLES || $na < self::MIN_SAMPLES || $pb === null || $pa === null) {
            return $base + ['verdict' => 'collecting', 'change' => null];
        }

        $change = $pb > 0 ? ($pa - $pb) / $pb : ($pa > 0 ? 1.0 : 0.0);
        $big = abs($change) >= $minChange && ($m !== 'cls' || abs($pa - $pb) >= self::MIN_CLS_CHANGE);

        // Is the shift in the share of good measurements more than chance?
        $pool = (($gb * $nb) + ($ga * $na)) / ($nb + $na);
        $se = sqrt(max($pool * (1 - $pool), 1e-9) * (1 / $nb + 1 / $na));
        $z = ($ga - $gb) / $se;

        $verdict = match (true) {
            $big && $change > 0 && $z <= -$minZ => 'worse',
            $big && $change < 0 && $z >= $minZ => 'better',
            default => 'same',
        };

        return $base + ['verdict' => $verdict, 'change' => round($change * 100, 1)];
    }

    /**
     * One word for the whole marker from its metrics and its page types:
     * worse if anything got worse, better if something improved and nothing
     * got worse, collecting while the main metrics lack data.
     */
    public static function overall(array $metrics, array $typeFlags = []): string
    {
        $all = array_merge(array_column($metrics, 'verdict'), array_column($typeFlags, 'verdict'));
        if (in_array('worse', $all, true)) {
            return 'worse';
        }
        if (in_array('better', $all, true)) {
            return 'better';
        }
        $core = array_intersect_key($metrics, array_flip(['lcp', 'inp', 'cls']));

        return count(array_filter($core, fn ($x) => $x['verdict'] === 'collecting')) === count($core) ? 'collecting' : 'same';
    }

    /**
     * Page types that moved on a Core Web Vital, worst first, as
     * [['type' => 'Product page', 'metric' => 'lcp', 'verdict' => 'worse', 'change' => 12.5], ...].
     */
    public static function typeFlags(array $types): array
    {
        $flags = [];
        foreach ($types as $type => $sides) {
            foreach (['lcp', 'inp', 'cls'] as $m) {
                $r = self::metric($m, $sides['before'] ?? [], $sides['after'] ?? [], true);
                if (in_array($r['verdict'], ['worse', 'better'], true)) {
                    $flags[] = ['type' => (string) $type, 'metric' => $m, 'verdict' => $r['verdict'], 'change' => $r['change'],
                        'before' => $r['before'], 'after' => $r['after']];
                }
            }
        }
        usort($flags, fn ($a, $b) => [$a['verdict'] === 'worse' ? 0 : 1, -abs($a['change'])] <=> [$b['verdict'] === 'worse' ? 0 : 1, -abs($b['change'])]);

        return $flags;
    }
}
