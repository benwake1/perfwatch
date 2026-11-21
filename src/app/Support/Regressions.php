<?php

namespace App\Support;

use App\Models\Deploy;
use App\Models\Site;

/**
 * Spots a Core Web Vital that has clearly got worse: the last 24 hours against
 * the 7 days before. A week of baseline evens out weekday/weekend swings, and
 * a few rules keep it from crying wolf: enough page views on both sides, a
 * real change (relative and absolute), and a result that's no longer good.
 */
class Regressions
{
    public const METRICS = ['lcp', 'inp', 'cls'];

    /** Page views each side needs for that metric. INP needs an interaction, so it has fewer. */
    public const MIN_RECENT = 100;

    public const MIN_BASELINE = 300;

    /** Worse by at least this share of the baseline... */
    public const MIN_CHANGE = 0.2;

    /** ...and at least this much, so tiny numbers don't alert (0.01 to 0.02 CLS is +100%). */
    public const MIN_ABSOLUTE = ['lcp' => 250, 'inp' => 40, 'cls' => 0.03];

    /** @return list<array{metric: string, before: float, after: float, change: float, rating: string, release: ?array}> */
    public static function detect(Site $site, ClickHouse $ch, ?int $now = null): array
    {
        $now ??= time();
        $recent = self::summary($site, $ch, $now - 86400, $now);
        $baseline = self::summary($site, $ch, $now - 8 * 86400, $now - 86400);

        $out = [];
        foreach (self::METRICS as $m) {
            $r = self::judge($m, $recent[$m] ?? null, (int) ($recent[$m.'_n'] ?? 0), $baseline[$m] ?? null, (int) ($baseline[$m.'_n'] ?? 0));
            if ($r) {
                $out[] = $r + ['release' => self::release($site, $now)];
            }
        }

        return $out;
    }

    /** The rule on its own, so it can be tested without data. */
    public static function judge(string $m, $after, int $afterN, $before, int $beforeN): ?array
    {
        if ($after === null || $before === null || $afterN < self::MIN_RECENT || $beforeN < self::MIN_BASELINE || (float) $before <= 0) {
            return null;
        }
        $after = (float) $after;
        $before = (float) $before;
        $change = $after / $before - 1;
        $rating = Fmt::rating($m, $after);
        if ($change < self::MIN_CHANGE || $after - $before < self::MIN_ABSOLUTE[$m] || $rating === 'good') {
            return null;
        }

        return ['metric' => $m, 'before' => $before, 'after' => $after, 'change' => $change, 'rating' => $rating];
    }

    private static function summary(Site $site, ClickHouse $ch, int $from, int $to): array
    {
        $f = new Filters;
        $f->from = $from;
        $f->to = $to;
        $f->hours = max(1, (int) ceil(($to - $from) / 3600));

        return (new Metrics($ch, $site, $f))->summary();
    }

    /** The latest release in the last day: the first suspect. */
    private static function release(Site $site, int $now): ?array
    {
        $d = Deploy::where('site_id', $site->id)->where('kind', 'release')
            ->where('deployed_at', '>=', gmdate('Y-m-d H:i:s', $now - 86400))
            ->orderByDesc('deployed_at')->first();

        return $d ? ['name' => $d->release, 'at' => $d->deployed_at->format('D j M H:i').' UTC', 'url' => route('site.release', [$site, $d])] : null;
    }
}
