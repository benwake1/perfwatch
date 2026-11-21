<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Support\ClickHouse;
use App\Support\LabBudgets;
use App\Support\Notices;
use App\Support\PageSlowdowns;
use App\Support\PageWeight;
use Illuminate\Console\Command;
use Throwable;

/**
 * Hourly: refresh the "worth a look" notices shown in the app. Pages that
 * got heavier in lab tests, and busy pages that got slower for real visitors.
 * Nothing is sent anywhere. A kind that fails to check is left as it was,
 * rather than resolving its notices.
 */
class RefreshNotices extends Command
{
    protected $signature = 'perf:notices';

    protected $description = 'Refresh the in-app notices about pages that got heavier or slower';

    public function handle(): int
    {
        $ch = ClickHouse::make();
        $kinds = [
            'page_heavier' => fn (Site $s) => PageWeight::find($s, $ch),
            'page_slower' => fn (Site $s) => PageSlowdowns::find($s, $ch),
            'lab_budget' => fn (Site $s) => LabBudgets::find($s, $ch),
        ];
        $failed = false;
        foreach (Site::orderBy('name')->get() as $site) {
            foreach ($kinds as $kind => $find) {
                try {
                    $found = $find($site);
                    Notices::sync($site, $kind, $found);
                    if ($found) {
                        $this->line("{$site->name}: ".count($found)." $kind");
                    }
                } catch (Throwable $e) {
                    $failed = true;
                    $this->error("{$site->name} $kind: {$e->getMessage()}");
                }
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
