<?php

namespace App\Console\Commands;

use App\Models\LabTask;
use App\Models\Site;
use App\Support\A11y\Scans;
use Illuminate\Console\Command;

class QueueA11yScans extends Command
{
    protected $signature = 'perf:a11y {site? : Scan this site now, whatever its schedule}';

    protected $description = 'Queue accessibility scans for sites that turned on the weekly scan and are due one';

    public function handle(): int
    {
        // Finish scans that are done or out of time, even when no one opens their page: a release waiting on one then gets its scan.
        foreach (LabTask::where('kind', 'a11y')->where('status', 'running')->get() as $task) {
            Scans::refresh($task);
        }
        $sites = $this->argument('site')
            ? Site::whereKey($this->argument('site'))->get()
            : Site::where('a11y_weekly', true)
                ->where(fn ($q) => $q->whereNull('a11y_last_queued_at')->orWhere('a11y_last_queued_at', '<=', now()->subDays(Scans::WEEK_DAYS)->addHour()))
                ->get();

        foreach ($sites as $site) {
            $latest = Scans::latest($site);
            if ($latest && Scans::refresh($latest)->status === 'running') {
                $this->line("{$site->name}: a scan is still running");
                continue;
            }
            $task = Scans::queue($site, null, $this->argument('site') ? 'manual' : 'weekly');
            $this->info($task ? "{$site->name}: queued {$task->spec['pages']} pages" : "{$site->name}: no pages to scan");
        }

        return self::SUCCESS;
    }
}
