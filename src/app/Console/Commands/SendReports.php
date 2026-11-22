<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Support\ReportMail;
use App\Support\SystemStatus;
use Illuminate\Console\Command;
use Throwable;

class SendReports extends Command
{
    protected $signature = 'perf:send-reports';

    protected $description = 'Email last month\'s client report to each site\'s recipients (from the 1st, 07:00 UTC)';

    public function handle(): int
    {
        if (! SystemStatus::mailReady()) {
            return self::SUCCESS; // System status already says email isn't set up
        }
        $now = now();
        foreach (Site::whereNotNull('report_recipients')->get() as $site) {
            try {
                if ($line = ReportMail::run($site, $now)) {
                    $this->line("{$site->name}: $line");
                }
            } catch (Throwable $e) {
                report($e);
                $this->error("{$site->name}: ".$e->getMessage());
            }
        }

        return self::SUCCESS;
    }
}
