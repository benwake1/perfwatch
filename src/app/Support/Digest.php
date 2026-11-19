<?php

namespace App\Support;

use App\Models\Site;

/** The numbers behind the weekly summary email: last 7 days against the 7 before. */
class Digest
{
    public static function forSite(Site $site, ?ClickHouse $ch = null): array
    {
        $f = new Filters; // last 7 days, no filters
        $m = new Metrics($ch ?? ClickHouse::make(), $site, $f);
        $summary = $m->summary();
        $previous = $m->previousSummary();
        $targets = $m->targetStatus($site->targetList());

        return [
            'site' => $site,
            'summary' => $summary,
            'previous' => $previous,
            'insights' => ($summary['views'] ?? 0) ? Insights::build($summary, $previous, $m->pageTypes(30), $m->scriptHosts(5), $f, $m->cacheSplit(), $targets) : [],
            'targets' => $targets,
            'url' => route('site', $site),
        ];
    }

    /** True when the server has a real mail transport (not the default "log"). */
    public static function mailReady(): bool
    {
        return ! in_array(config('mail.default'), ['log', 'array', null], true);
    }
}
