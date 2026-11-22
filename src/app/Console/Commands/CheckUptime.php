<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Support\Certificate;
use App\Support\ClickHouse;
use App\Support\Uptime;
use Illuminate\Console\Command;
use Throwable;

class CheckUptime extends Command
{
    protected $signature = 'perf:uptime {site? : Check this site now, whatever its interval}';

    protected $description = 'Check that sites with uptime checks turned on are answering';

    public function handle(): int
    {
        $now = now();
        $one = $this->argument('site');
        $enabled = $one ? Site::whereKey($one)->get() : Site::where('uptime_enabled', true)->get();
        $this->certificates($one ? $enabled : $enabled->filter(fn (Site $s) => Certificate::due($s, $now)), $now);

        $sites = $one ? $enabled : $enabled->filter(fn (Site $s) => Uptime::due($s, $now))->values();
        if ($sites->isEmpty()) {
            return self::SUCCESS;
        }

        $results = Uptime::check($sites);
        $rows = [];
        foreach ($sites as $site) {
            $r = $results[$site->id];
            $rows[] = ['site_id' => $site->id, 'checked_at' => $now->copy()->utc()->format('Y-m-d H:i:s'), 'ok' => $r['ok'] ? 1 : 0,
                'status' => $r['status'], 'ms' => $r['ms'], 'error' => $r['error']];
            [$event, $since] = Uptime::apply($site, $r, $now);
            $this->line("{$site->name}: ".($r['ok'] ? "up ({$r['status']}, {$r['ms']} ms)" : "failed ({$r['error']})"));
            if ($event) {
                [$subject, $done] = Uptime::notify($site, $event, $since, $now);
                $this->info("$subject".($done ? ': '.implode(', ', $done) : ': nobody to tell'));
            }
        }
        try {
            ClickHouse::make()->insert('uptime_checks', $rows);
        } catch (Throwable $e) {
            // The state on the site is already saved, so alerts still work while ClickHouse is away.
            $this->error($e->getMessage());
        }

        return self::SUCCESS;
    }

    /** Read each HTTPS certificate that's due and warn when one is close to expiring. */
    private function certificates($sites, $now): void
    {
        foreach ($sites as $site) {
            if (! str_starts_with($site->origin, 'https://')) {
                continue;
            }
            try {
                $cert = Certificate::read($site->host());
            } catch (Throwable) {
                $cert = null;
            }
            $warn = Certificate::apply($site, $cert, $now);
            $this->line("{$site->name}: certificate ".($cert ? 'expires '.$cert['expires']->toDateString() : 'not readable'));
            if ($warn !== null) {
                [$subject, $done] = Certificate::notify($site, $warn, $now);
                $this->info($subject.($done ? ': '.implode(', ', $done) : ': nobody to tell'));
            }
        }
    }
}
