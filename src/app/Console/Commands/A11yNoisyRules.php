<?php

namespace App\Console\Commands;

use App\Support\A11y\Statuses;
use App\Support\ClickHouse;
use Illuminate\Console\Command;

/**
 * Which checks people most often mark "not a real problem", across every site
 * (also on the System status page). See Statuses::noisy.
 */
class A11yNoisyRules extends Command
{
    protected $signature = 'a11y:noisy {--min=1 : Only rules marked this many times or more}';

    protected $description = 'List accessibility rules by how often their issues are marked not a real problem';

    public function handle(): int
    {
        $rows = Statuses::noisy(ClickHouse::make(), (int) $this->option('min'));
        if (! $rows) {
            $this->info('No issues have been marked not a real problem yet.');

            return self::SUCCESS;
        }
        $this->table(['Rule', 'Marked not a real problem', 'Failing issues in the latest scans'], array_map('array_values', $rows));

        return self::SUCCESS;
    }
}
