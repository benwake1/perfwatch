<?php

namespace App\Support;

use App\Models\Site;

/**
 * Lab budgets: hard limits on a tested page, such as "JavaScript under 500 KB"
 * or "score at least 70". Checked against each page's latest lab test, and
 * against staging checks before a release.
 */
class LabBudgets
{
    /** metric => [label, unit, 'max' or 'min']. Bytes are entered in KB. */
    public const METRICS = [
        'score' => ['Lighthouse score', '', 'min'],
        'lcp' => ['LCP', 'ms', 'max'],
        'tbt' => ['TBT', 'ms', 'max'],
        'cls' => ['CLS', '', 'max'],
        'fcp' => ['FCP', 'ms', 'max'],
        'page_bytes' => ['Page weight', 'KB', 'max'],
        'js' => ['JavaScript', 'KB', 'max'],
        'img' => ['Images', 'KB', 'max'],
        'css' => ['CSS', 'KB', 'max'],
        'font' => ['Fonts', 'KB', 'max'],
        'requests' => ['Requests', '', 'max'],
    ];

    /** @return list<array{path: string, device: string, metric: string, value: float}> */
    public static function list(Site $site): array
    {
        return array_values(array_filter($site->lab_budgets ?? [], fn ($b) => isset($b['path'], $b['device'], $b['metric'], $b['value'], self::METRICS[$b['metric']])));
    }

    public static function applies(array $b, string $path, string $device): bool
    {
        return ($b['path'] === '*' || $b['path'] === $path) && ($b['device'] === '*' || $b['device'] === $device);
    }

    /** A run's value for a budget metric, in the units budgets use (KB for bytes). Null when unknown. */
    public static function measure(string $metric, array $run): ?float
    {
        if (in_array($metric, ['js', 'img', 'css', 'font'], true)) {
            $types = is_array($run['weight_by_type'] ?? null) ? $run['weight_by_type'] : json_decode((string) ($run['weight_by_type'] ?? ''), true);

            return is_array($types) && isset($types[$metric]) ? $types[$metric] / 1024 : null;
        }
        $v = $run[$metric] ?? null;
        if ($v === null || $v === '') {
            return null;
        }

        return $metric === 'page_bytes' ? $v / 1024 : (float) $v;
    }

    /**
     * Every budget that applies to this run, with its value and whether it
     * passed. 'over' is how far past the limit, as a ratio (1.2 = 20% over).
     *
     * @return list<array{metric: string, label: string, limit: float, value: ?float, pass: ?bool, over: ?float, text: string}>
     */
    public static function check(array $budgets, array $run, string $path, string $device): array
    {
        $out = [];
        // The most specific budget for a metric wins: this page and device, then either, then the whole site.
        $chosen = [];
        foreach ($budgets as $b) {
            if (! self::applies($b, $path, $device)) {
                continue;
            }
            $rank = ($b['path'] !== '*' ? 2 : 0) + ($b['device'] !== '*' ? 1 : 0);
            if (! isset($chosen[$b['metric']]) || $rank > $chosen[$b['metric']][0]) {
                $chosen[$b['metric']] = [$rank, $b];
            }
        }
        foreach (self::METRICS as $metric => [$label, $unit, $dir]) {
            if (! isset($chosen[$metric])) {
                continue;
            }
            $limit = (float) $chosen[$metric][1]['value'];
            $v = self::measure($metric, $run);
            $pass = $v === null ? null : ($dir === 'min' ? $v >= $limit : $v <= $limit);
            $over = $v === null || $limit <= 0 || $v <= 0 ? null : ($dir === 'min' ? $limit / $v : $v / $limit);
            $out[] = ['metric' => $metric, 'label' => $label, 'limit' => $limit, 'value' => $v, 'pass' => $pass, 'over' => $over,
                'text' => $label.' '.self::fmt($metric, $v).($dir === 'min' ? ', at least ' : ', limit ').self::fmt($metric, $limit)];
        }

        return $out;
    }

    public static function fmt(string $metric, ?float $v): string
    {
        if ($v === null) {
            return '–';
        }

        return match (self::METRICS[$metric][1]) {
            'ms' => $v >= 1000 ? number_format($v / 1000, 2).' s' : number_format($v).' ms',
            'KB' => $v >= 1024 ? number_format($v / 1024, 2).' MB' : number_format($v).' KB',
            default => $metric === 'cls' ? number_format($v, 2) : number_format($v),
        };
    }

    /**
     * Notices for budgets the latest lab test of a page missed, for Notices::sync.
     */
    public static function find(Site $site, ClickHouse $ch): array
    {
        $budgets = self::list($site);
        if (! $budgets) {
            return [];
        }
        $rows = $ch->select("
            SELECT url, path, device, max(run_at) AS last_run,
                argMax(score, run_at) AS score, argMax(lcp, run_at) AS lcp, argMax(tbt, run_at) AS tbt, argMax(cls, run_at) AS cls,
                argMax(fcp, run_at) AS fcp, argMax(page_bytes, run_at) AS page_bytes, argMax(requests, run_at) AS requests,
                argMax(weight_by_type, run_at) AS weight_by_type
            FROM lab_runs
            WHERE site_id = {site:UInt32} AND source = 'local' AND error = '' AND run_at >= now() - INTERVAL 2 DAY
            GROUP BY url, path, device
        ", ['site' => $site->id]);

        $out = [];
        foreach ($rows as $r) {
            $path = $r['path'] ?: '/';
            foreach (self::check($budgets, $r, $path, $r['device']) as $c) {
                if ($c['pass'] !== false) {
                    continue;
                }
                $out[md5('budget|'.$r['device'].'|'.$r['url'].'|'.$c['metric'])] = [
                    'level' => $c['over'] >= 1.25 ? 'poor' : 'ni',
                    'title' => "$path on {$r['device']} is over budget: {$c['text']}",
                    'detail' => 'The latest lab test, '.$r['last_run'].' UTC. Budgets are set in the site’s settings.',
                    'href' => route('site.lab', $site, false).'#'.PageWeight::anchor($r['device'], $path),
                    'value' => round($c['over'], 3),
                    'data' => ['url' => $r['url'], 'device' => $r['device'], 'metric' => $c['metric'], 'value' => $c['value'], 'limit' => $c['limit']],
                ];
            }
        }

        return $out;
    }
}
