<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Support\LabPages;
use App\Support\LabTasks;
use App\Support\LabThrottling;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Redis;

class QueueLabTests extends Command
{
    protected $signature = 'perf:lab {site? : Site id} {--now : Ignore the interval and queue immediately}';

    protected $description = 'Queue Lighthouse lab tests for sites that are due';

    public function handle(): int
    {
        $sites = $this->argument('site') ? Site::whereKey($this->argument('site'))->get() : Site::all();

        foreach ($sites as $site) {
            $due = $this->option('now') || $this->argument('site')
                || ! $site->lab_last_queued_at
                || $site->lab_last_queued_at->lte(now()->subMinutes($site->lab_interval_minutes));

            if (! $due || (! LabPages::urls($site) && ! $site->flows()->where('enabled', true)->exists())) {
                continue;
            }

            $count = self::queue($site);
            $this->info("{$site->name}: queued $count lab tests");
        }

        return self::SUCCESS;
    }

    public static function queue(Site $site): int
    {
        $count = 0;
        foreach (LabPages::urls($site) as $url) {
            foreach ($site->lab_devices ?: ['mobile'] as $device) {
                Redis::rpush(config('perf.lab_queue'), json_encode([
                    'site_id' => $site->id,
                    'url' => $url,
                    'device' => $device,
                    'runs' => 3,
                    'throttling' => LabThrottling::current(),
                    'queued_at' => now()->toIso8601String(),
                ], JSON_UNESCAPED_SLASHES));
                $count++;
            }
        }

        // User flows go on the same schedule.
        $count += LabTasks::queueFlows($site);

        // Only when something was queued: run-lab-test reads this as "tests are running".
        if ($count) {
            $site->forceFill(['lab_last_queued_at' => now()])->save();
        }

        return $count;
    }
}
