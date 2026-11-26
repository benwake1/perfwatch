<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Support\A11y\ManualChecks;
use App\Support\ClickHouse;
use App\Support\LabBudgets;
use App\Support\MissAlerts;
use App\Support\Notices;
use App\Support\PageSlowdowns;
use App\Support\PageWeight;
use Illuminate\Console\Command;
use Throwable;

/**
 * Hourly: refresh the "worth a look" notices shown in the app. Pages that
 * got heavier in lab tests, and busy pages that got slower for real visitors.
 * Missed lab budgets and field targets are also alerted (once, with a
 * recovery message) by email and webhook. A kind that fails to check is left as it was,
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
                    if ($kind === 'lab_budget') {
                        $this->alerts(MissAlerts::run($site, 'lab_budget', $found));
                    }
                    if ($found) {
                        $this->line("{$site->name}: ".count($found)." $kind");
                    }
                } catch (Throwable $e) {
                    $failed = true;
                    $this->error("{$site->name} $kind: {$e->getMessage()}");
                }
            }
            try {
                // Accessibility results checked by hand that expire soon, have expired, or may be out of date.
                $found = ManualChecks::notices($site, $ch);
                Notices::sync($site, 'a11y_manual', $found);
                $this->alerts(ManualChecks::remind($site, $found));
            } catch (Throwable $e) {
                $failed = true;
                $this->error("{$site->name} accessibility checks: {$e->getMessage()}");
            }
            try {
                [$missed, $unknown] = MissAlerts::targets($site, $ch);
                $this->alerts(MissAlerts::run($site, 'field_target', $missed, $unknown));
            } catch (Throwable $e) {
                $failed = true;
                $this->error("{$site->name} targets: {$e->getMessage()}");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function alerts(array $sent): void
    {
        foreach ($sent as $subject => $done) {
            $this->info($subject.($done ? ': '.implode(', ', $done) : ': nobody to tell'));
        }
    }
}
