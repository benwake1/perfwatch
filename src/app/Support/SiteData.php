<?php

namespace App\Support;

use App\Models\Notice;
use App\Models\Site;
use Illuminate\Support\Collection;

/**
 * The numbers behind the overview, metric and lab pages, put together once so
 * the dashboard and the MCP server (AI assistants) show exactly the same thing.
 */
class SiteData
{
    /** Summary, the period before, targets, "what needs attention" and open notices. */
    public static function overview(Site $site, Filters $f, Metrics $m, bool $notices = true): array
    {
        $summary = $m->summary();
        $previous = $m->previousSummary();
        $targets = $m->targetStatus($site->targetList());

        return [
            'summary' => $summary,
            'previous' => $previous,
            'targets' => $targets,
            'insights' => Insights::build($summary, $previous, $m->pageTypes(30), $m->scriptHosts(5), $f, $m->cacheSplit(), $targets),
            'notices' => $notices ? self::openNotices($site) : collect(),
        ];
    }

    /** Open notices for a site, poor first, then newest. @return Collection<int, Notice> */
    public static function openNotices(Site $site, int $limit = 20): Collection
    {
        return Notice::open()->where('site_id', $site->id)->orderByRaw("CASE level WHEN 'poor' THEN 0 ELSE 1 END")->orderByDesc('first_seen_at')
            ->limit($limit)->get();
    }

    /** The breakdowns a metric page offers: ClickHouse column => label. */
    public static function splitColumns(string $metric): array
    {
        $columns = ['template' => 'Page type', 'device' => 'Device', 'browser' => 'Browser', 'country' => 'Country', 'connection' => 'Connection', 'nav_type' => 'Navigation'];
        if ($metric === 'inp') {
            $columns += ['inp_type' => 'Interaction type', 'inp_load_state' => 'Page state when interacting'];
        }
        $columns['cacheable'] = 'Full-page cache';

        return $columns;
    }

    /**
     * A metric split by each column: column => {label, key, rows, sparks}.
     * $only limits it to some columns; $sparks adds the per-row trend lines.
     */
    public static function splits(Metrics $m, string $metric, ?array $only = null, bool $sparks = true, int $limit = 10): array
    {
        $splits = [];
        foreach (self::splitColumns($metric) as $column => $label) {
            if ($only !== null && ! in_array($column, $only, true)) {
                continue;
            }
            $rows = $m->byColumn($metric, $column, $limit);
            $splits[$column] = ['label' => $label, 'key' => Filters::keyFor($column), 'rows' => $rows];
            if ($sparks) {
                $splits[$column]['sparks'] = $rows ? (object) $m->byColumnTrend($metric, $column, array_column($rows, 'value')) : (object) [];
            }
        }
        // Only sites that send <meta name="page-cacheable"> (e.g. Magento with the PerfWatch module) get this split.
        if (isset($splits['cacheable']) && ! array_filter($splits['cacheable']['rows'], fn ($r) => $r['value'] !== '(not set)')) {
            unset($splits['cacheable']);
        }

        return $splits;
    }

    /** Where the time goes: LCP parts, elements and resources; INP phases, elements and scripts; CLS elements. */
    public static function diagnosis(Metrics $m, string $metric, bool $trends = true): array
    {
        return match ($metric) {
            'lcp' => ['parts' => $m->lcpParts()] + ($trends ? ['partsTrend' => $m->lcpPartsTrend()] : []) + ['elements' => $m->lcpElements(), 'resources' => $m->lcpResources()],
            'inp' => ['parts' => $m->inpPhases()] + ($trends ? ['partsTrend' => $m->inpPhasesTrend()] : []) + ['elements' => $m->inpElements(), 'scripts' => $m->scriptHosts(10)],
            'cls' => ['elements' => $m->clsElements()],
            default => [],
        };
    }

    /** The latest lab result per page and device, with field p75 and each budget checked. */
    public static function lab(Site $site, Metrics $m): array
    {
        $budgets = LabBudgets::list($site);

        return array_map(fn ($r) => $r + [
            'budgets' => ($r['runs_total'] ?? 0) && ($r['error'] ?? '') === '' ? LabBudgets::check($budgets, $r, $r['path'] ?: '/', $r['device']) : [],
        ], $m->labVsField());
    }
}
