<?php

namespace App\Support;

/**
 * Turns the numbers into a short "what needs attention" list for the
 * overview: regressions against the previous period, the page types with
 * the most poor experiences, and the heaviest third-party script.
 */
class Insights
{
    /**
     * @return array<int, array{level:string, title:string, detail:string, metric:?string, filter:array, page:?string}>
     */
    public static function build(array $now, array $before, array $pageTypes, array $scripts, Filters $f, array $cache = [], array $targets = []): array
    {
        $out = [];
        $period = strtolower($f->rangeLabel());
        $period = str_replace('last ', 'previous ', $period);

        // 1. Regressions and improvements against the previous period.
        foreach (Metrics::CORE as $m) {
            $pct = Fmt::delta($now, $before, $m);
            if ($pct === null) {
                continue;
            }
            $cur = $now[$m];
            $prev = $before[$m];
            $change = $pct / 100;
            $label = Fmt::LABELS[$m];
            if ($change >= 0.1) {
                $out[] = [
                    'level' => Fmt::rating($m, $cur) === 'good' ? 'ni' : 'poor',
                    'title' => sprintf('%s is %d%% worse than the %s', $label, round($change * 100), $period),
                    'detail' => sprintf('p75 went from %s to %s.', Fmt::value($m, $prev), Fmt::value($m, $cur)),
                    'metric' => $m, 'filter' => [], 'page' => null, 'rank' => 1 + $change,
                ];
            } elseif ($change <= -0.1) {
                $out[] = [
                    'level' => 'good',
                    'title' => sprintf('%s improved %d%% on the %s', $label, round(-$change * 100), $period),
                    'detail' => sprintf('p75 went from %s to %s.', Fmt::value($m, $prev), Fmt::value($m, $cur)),
                    'metric' => $m, 'filter' => [], 'page' => null, 'rank' => 0.2,
                ];
            }
        }

        // 2. Page types where the most visits have a poor experience (skip if already filtered to one).
        if (! isset($f->active['type'])) {
            $total = max(1, array_sum(array_column($pageTypes, 'views')));
            foreach (Metrics::CORE as $m) {
                $worst = null;
                foreach ($pageTypes as $t) {
                    $n = $t[$m.'_n'] ?? 0;
                    if ($n < max(30, 0.02 * $total)) {
                        continue;
                    }
                    $share = ($t[$m.'_poor'] ?? 0) / $n;
                    if (! $worst || $share > $worst['share']) {
                        $worst = ['type' => $t['value'], 'share' => $share, 'p75' => $t[$m] ?? null, 'views' => $t['views']];
                    }
                }
                if ($worst && $worst['share'] >= 0.1) {
                    $out[] = [
                        'level' => $worst['share'] >= 0.25 ? 'poor' : 'ni',
                        'title' => sprintf('%s: %d%% of visits have a poor %s', $worst['type'], round($worst['share'] * 100), Fmt::LABELS[$m]),
                        'detail' => sprintf('p75 %s across %s page views.', Fmt::value($m, $worst['p75']), number_format($worst['views'])),
                        'metric' => $m, 'filter' => ['type' => $worst['type']], 'page' => null, 'rank' => 1 + $worst['share'],
                    ];
                }
            }
        }

        // 3. The third-party script most often behind slow interactions.
        foreach ($scripts as $s) {
            if ($s['third_party'] && $s['slow'] > 0) {
                $out[] = [
                    'level' => 'ni',
                    'title' => sprintf('%s slows down interactions', $s['host']),
                    'detail' => sprintf('It ran the longest script in %s slow interactions (%s of script time).', number_format($s['slow']), Fmt::value('inp', $s['script_ms'])),
                    'metric' => null, 'filter' => [], 'page' => 'third', 'rank' => 1.05,
                ];
                break;
            }
        }

        // 4. Pages that can't use the full-page cache (Magento cacheable="false"), when they're slower.
        $byState = array_column($cache, null, 'value');
        $off = $byState['not cacheable'] ?? null;
        $on = $byState['cacheable'] ?? null;
        $cacheViews = array_sum(array_column($cache, 'views'));
        if (! isset($f->active['cache']) && $off && $on && ($off['ttfb_n'] ?? 0) >= 20 && ($on['ttfb_n'] ?? 0) >= 20
            && $off['views'] >= 0.05 * $cacheViews && $off['ttfb'] > 1.5 * $on['ttfb']) {
            $out[] = [
                'level' => Fmt::rating('ttfb', $off['ttfb']) === 'good' ? 'ni' : 'poor',
                'title' => sprintf("%d%% of page views can't use the full-page cache", round(100 * $off['views'] / $cacheViews)),
                'detail' => sprintf('Their TTFB p75 is %s, against %s on cacheable pages. Look for cacheable="false" in their layout XML.',
                    Fmt::value('ttfb', $off['ttfb']), Fmt::value('ttfb', $on['ttfb'])),
                'metric' => 'ttfb', 'filter' => ['cache' => 'not cacheable'], 'page' => null,
                'rank' => 1 + min(1, $off['ttfb'] / max(1, $on['ttfb']) / 10),
            ];
        }

        // 5. Targets the site set itself and is missing (with enough data to be sure).
        foreach ($targets as $t) {
            if ($t['met'] !== false || $t['n'] < 30) {
                continue;
            }
            $label = Fmt::LABELS[$t['metric']];
            $out[] = [
                'level' => $t['over'] >= 0.25 ? 'poor' : 'ni',
                'title' => sprintf('%s: %s is over its %s target', $t['type'] === '*' ? 'Whole site' : $t['type'], $label, Fmt::value($t['metric'], $t['value'])),
                'detail' => sprintf('p75 is %s, %d%% over.', Fmt::value($t['metric'], $t['p75']), max(1, round($t['over'] * 100))),
                'metric' => $t['metric'], 'filter' => $t['type'] === '*' ? [] : ['type' => $t['type']], 'page' => null,
                'rank' => 1.1 + min(1, $t['over']),
            ];
        }

        usort($out, fn ($a, $b) => $b['rank'] <=> $a['rank']);

        return array_slice($out, 0, 6);
    }
}
