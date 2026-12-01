<?php

namespace App\Console\Commands;

use App\Support\A11y\Timings;
use App\Support\ClickHouse;
use Illuminate\Console\Command;

/** Where accessibility scans spend their time, across every site (also on the System status page). See Timings. */
class A11yTimings extends Command
{
    protected $signature = 'a11y:timings {--days=7 : Scans from this many days back}';

    protected $description = 'Show how long accessibility scans take per page and per check';

    public function handle(): int
    {
        $ch = ClickHouse::make();
        $days = max(1, (int) $this->option('days'));
        $pages = Timings::pages($ch, $days);
        if (! $pages) {
            $this->info("No accessibility scans in the last {$days} days.");

            return self::SUCCESS;
        }
        $this->line('Pages (whole job: opening the page and every check)');
        $this->table(['Device', 'Tier', 'Pages', 'p50 s', 'p90 s', 'Errors'], array_map('array_values', $pages));
        $this->line('Checks, slowest first');
        $this->table(['Device', 'Check', 'Pages', 'Average s', 'p90 s', 'Ran out of time'], array_map('array_values', Timings::steps($ch, $days)));

        return self::SUCCESS;
    }
}
