<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use Illuminate\Console\Command;

class PruneAudit extends Command
{
    protected $signature = 'perf:prune-audit';

    protected $description = 'Delete audit log entries older than the retention period (AUDIT_RETENTION_DAYS, default 365)';

    public function handle(): int
    {
        $days = max(1, (int) config('perf.audit_retention_days', 365));
        $n = AuditLog::where('created_at', '<', now()->subDays($days))->delete();
        $this->info("Removed $n audit log ".($n === 1 ? 'entry' : 'entries')." older than $days days.");

        return self::SUCCESS;
    }
}
