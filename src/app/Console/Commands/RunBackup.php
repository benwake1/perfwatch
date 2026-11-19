<?php

namespace App\Console\Commands;

use App\Support\Backup;
use Illuminate\Console\Command;

class RunBackup extends Command
{
    protected $signature = 'perf:backup
        {--if-requested : Only when someone clicked "Back up now"}
        {--if-stale : Skip when a good backup ran in the last 20 hours}
        {--local : Don\'t copy it off the server}';

    protected $description = 'Back up Postgres and ClickHouse to /backups, then copy off the server if set up';

    public function handle(): int
    {
        if ($this->option('if-requested') && ! Backup::takeRequested()) {
            return self::SUCCESS;
        }
        if ($this->option('if-stale') && Backup::recent()) {
            $this->info('A backup ran in the last 20 hours, so skipping.');

            return self::SUCCESS;
        }

        $s = Backup::run(! $this->option('local'));
        if (! $s['ok']) {
            $this->error($s['error']);

            return self::FAILURE;
        }
        $this->info(sprintf('Backup %s saved (%s)%s.', $s['name'], self::size($s['size']),
            $s['uploaded'] ? " and copied to {$s['uploaded']}" : ', on this server only'));

        return self::SUCCESS;
    }

    public static function size(int $bytes): string
    {
        return $bytes >= 1048576 ? round($bytes / 1048576, 1).' MB' : max(1, round($bytes / 1024)).' KB';
    }
}
