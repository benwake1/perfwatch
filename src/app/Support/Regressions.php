<?php

namespace App\Support;

use App\Models\Deploy;
use App\Models\Site;

/**
 * Spots a Core Web Vital that has clearly got worse: the last 24 hours against
 * the 7 days before. A week of baseline evens out weekday/weekend swings, and
 * a few rules keep it from crying wolf: enough page views on both sides, a
 * real change (relative and absolute), and a result that's no longer good.
 * The numbers live in config/perf.php under 'alerts'.
 *
 * A change that broke the "worse by" line but failed another rule is a near
 * miss: no email, but the status page lists it, so the rules can be tuned.
 */
class Regressions
{
    public const METRICS = ['lcp', 'inp', 'cls'];

    public static function rule(string $key)
    {
        return config("perf.alerts.$key");
    }

    /** Clear regressions only, each with the release that may have caused it. */
    public static function detect(Site $site, ClickHouse $ch, ?int $now = null): array
    {
        return array_values(array_filter(self::assess($site, $ch, $now), fn ($a) => $a['status'] === 'alert'));
    }

    /**
     * Every metric's verdict: 'alert', 'near' (worse, but a rule held it back,
     * with 'why') or 'ok'.
     *
     * @return list<array{metric: string, status: string, before: ?float, after: ?float, change: ?float, rating: string, why: ?string, release?: ?array}>
     */
    public static function assess(Site $site, ClickHouse $ch, ?int $now = null): array
    {
        $now ??= time();
        $recent = self::summary($site, $ch, $now - 86400, $now);
        $baseline = self::summary($site, $ch, $now - 8 * 86400, $now - 86400);

        $out = [];
        foreach (self::METRICS as $m) {
            $a = self::verdict($m, $recent[$m] ?? null, (int) ($recent[$m.'_n'] ?? 0), $baseline[$m] ?? null, (int) ($baseline[$m.'_n'] ?? 0));
            if ($a['status'] === 'alert') {
                $a['release'] = self::release($site, $now);
            }
            $out[] = $a;
        }

        return $out;
    }

    /** The rule on its own, so it can be tested without data. Null unless it's an alert. */
    public static function judge(string $m, $after, int $afterN, $before, int $beforeN): ?array
    {
        $v = self::verdict($m, $after, $afterN, $before, $beforeN);

        return $v['status'] === 'alert' ? array_diff_key($v, ['status' => 1, 'why' => 1]) : null;
    }

    public static function verdict(string $m, $after, int $afterN, $before, int $beforeN): array
    {
        $out = ['metric' => $m, 'status' => 'ok', 'before' => null, 'after' => null, 'change' => null, 'rating' => 'none', 'why' => null];
        if ($after === null || $before === null || (float) $before <= 0) {
            return $out;
        }
        $after = (float) $after;
        $before = (float) $before;
        $change = $after / $before - 1;
        $out = ['before' => $before, 'after' => $after, 'change' => $change, 'rating' => Fmt::rating($m, $after)] + $out;
        if ($change < self::rule('near_change')) {
            return $out;
        }

        $minChange = self::rule('min_change');
        $minAbs = self::rule("min_absolute.$m");
        $why = match (true) {
            $afterN < self::rule('min_views_recent') => "only $afterN page views in the last day (needs ".self::rule('min_views_recent').')',
            $beforeN < self::rule('min_views_baseline') => "only $beforeN page views in the week before (needs ".self::rule('min_views_baseline').')',
            $change < $minChange => round($change * 100).'% worse (alerts at '.round($minChange * 100).'%)',
            $after - $before < $minAbs => 'only '.self::amount($m, $after - $before).' worse (alerts at '.self::amount($m, $minAbs).')',
            $out['rating'] === 'good' => 'still good',
            default => null,
        };

        return ['status' => $why === null ? 'alert' : 'near', 'why' => $why] + $out;
    }

    /** A difference in a metric's own units: "120 ms", "0.02". */
    public static function amount(string $m, float $d): string
    {
        return $m === 'cls' ? number_format($d, 2) : number_format($d).' ms';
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
