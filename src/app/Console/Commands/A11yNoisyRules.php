<?php

namespace App\Console\Commands;

use App\Models\A11yIssueStatus;
use App\Models\Site;
use App\Support\A11y\Scans;
use App\Support\ClickHouse;
use Illuminate\Console\Command;

/**
 * Which checks people most often mark "not a real problem", across every site:
 * for each rule, how many issues were marked so, out of the issues the latest
 * scans found. A rule near the top is one to make stricter (or a hint).
 */
class A11yNoisyRules extends Command
{
    protected $signature = 'a11y:noisy {--min=1 : Only rules marked this many times or more}';

    protected $description = 'List accessibility rules by how often their issues are marked not a real problem';

    public function handle(): int
    {
        $ch = ClickHouse::make();
        $key = Scans::KEY;
        $marked = [];
        $found = [];
        foreach (A11yIssueStatus::where('status', 'false_positive')->get(['site_id', 'issue_key'])->groupBy('site_id') as $siteId => $rows) {
            foreach ($ch->select("SELECT rule, uniqExact($key) AS n FROM a11y_instances WHERE site_id = {site:UInt32} AND $key IN {keys:Array(String)} GROUP BY rule",
                ['site' => $siteId, 'keys' => $rows->pluck('issue_key')->all()]) as $r) {
                $marked[$r['rule']] = ($marked[$r['rule']] ?? 0) + (int) $r['n'];
            }
        }
        // Issues found, from each site's latest finished scan.
        foreach (Site::all() as $site) {
            if (! $task = Scans::latestDone($site)) {
                continue;
            }
            foreach ($ch->select("SELECT rule, uniqExact($key) AS n FROM a11y_instances WHERE site_id = {site:UInt32} AND task_id = {task:String} AND kind = 'fail' GROUP BY rule",
                ['site' => $task->site_id, 'task' => $task->id]) as $r) {
                $found[$r['rule']] = ($found[$r['rule']] ?? 0) + (int) $r['n'];
            }
        }
        $rows = collect($marked)->filter(fn ($n) => $n >= (int) $this->option('min'))->sortDesc()
            ->map(fn ($n, $rule) => [$rule, $n, $found[$rule] ?? 0])->values()->all();
        if (! $rows) {
            $this->info('No issues have been marked not a real problem yet.');

            return self::SUCCESS;
        }
        $this->table(['Rule', 'Marked not a real problem', 'Failing issues in the latest scans'], $rows);

        return self::SUCCESS;
    }
}
