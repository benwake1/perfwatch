<?php

namespace App\Support;

use App\Models\Site;

/**
 * The busiest pages that got clearly slower for real visitors: each page's
 * 75th percentile LCP, INP and CLS in the last 24 hours against the 7 days
 * before. The same idea as the site-wide regression alerts, with its own
 * minimums (NOTICE_PAGE_*), since one page has far fewer views than a site.
 */
class PageSlowdowns
{
    public const METRICS = ['lcp', 'inp', 'cls'];

    /**
     * Notices for Notices::sync, keyed by metric and path.
     *
     * @return array<string, array{level: string, title: string, detail: string, href: string, value: float, data: array}>
     */
    public static function find(Site $site, ClickHouse $ch, ?int $now = null): array
    {
        $out = [];
        foreach (self::assess($site, $ch, $now) as $path => $changes) {
            foreach ($changes as $m => $c) {
                $out[md5($m.'|'.$path)] = [
                    'level' => $c['rating'] === 'poor' ? 'poor' : 'ni',
                    'title' => "$path got slower: ".Fmt::LABELS[$m].' '.Fmt::value($m, $c['before']).' → '.Fmt::value($m, $c['after']),
                    'detail' => round($c['change'] * 100).'% worse for real visitors in the last day than the week before, now '
                        .($c['rating'] === 'poor' ? 'poor' : 'needs improvement').'. '.number_format($c['views']).' views in the last day.',
                    'href' => route('site.metric', [$site, $m], false).'?'.http_build_query(['path' => $path]),
                    'value' => $c['after'],
                    'data' => ['path' => $path, 'metric' => $m, 'before' => $c['before'], 'after' => $c['after'], 'change' => $c['change']],
                ];
            }
        }

        return $out;
    }

    /**
     * Slower pages: path => metric => {before, after, change, rating, views}.
     * Only the clearly slower metrics are included.
     */
    public static function assess(Site $site, ClickHouse $ch, ?int $now = null): array
    {
        $now ??= time();
        $cols = [];
        foreach (self::METRICS as $m) {
            $cols[] = "quantileTDigestIf(0.75)($m, recent) AS {$m}_r, countIf($m IS NOT NULL AND recent) AS {$m}_rn";
            $cols[] = "quantileTDigestIf(0.75)($m, NOT recent) AS {$m}_b, countIf($m IS NOT NULL AND NOT recent) AS {$m}_bn";
        }
        $limit = max(1, (int) config('perf.notices.pages'));
        $rows = $ch->select('
            WITH started_at >= toDateTime({mid:UInt32}) AS recent
            SELECT path, countIf(recent) AS views, '.implode(', ', $cols).'
            FROM pageviews FINAL
            WHERE site_id = {site:UInt32} AND started_at >= toDateTime({from:UInt32}) AND started_at < toDateTime({to:UInt32})
            GROUP BY path ORDER BY count() DESC LIMIT '.$limit.'
        ', ['site' => $site->id, 'from' => $now - 8 * 86400, 'mid' => $now - 86400, 'to' => $now]);

        $out = [];
        foreach ($rows as $r) {
            foreach (self::METRICS as $m) {
                $c = self::judge($m, $r["{$m}_r"], (int) $r["{$m}_rn"], $r["{$m}_b"], (int) $r["{$m}_bn"]);
                if ($c) {
                    $out[$r['path'] ?: '/'][$m] = $c + ['views' => (int) $r['views']];
                }
            }
        }

        return $out;
    }

    /** The rule on its own. Null unless clearly slower, with enough views, and not still good. */
    public static function judge(string $m, $after, int $afterN, $before, int $beforeN): ?array
    {
        if ($after === null || $before === null || (float) $before <= 0
            || $afterN < (int) config('perf.notices.page_min_views_recent')
            || $beforeN < (int) config('perf.notices.page_min_views_baseline')) {
            return null;
        }
        $after = (float) $after;
        $before = (float) $before;
        $change = $after / $before - 1;
        $rating = Fmt::rating($m, $after);
        if ($change < (float) config('perf.notices.page_change')
            || $after - $before < (float) config("perf.alerts.min_absolute.$m") || $rating === 'good') {
            return null;
        }

        return ['before' => $before, 'after' => $after, 'change' => $change, 'rating' => $rating];
    }
}
