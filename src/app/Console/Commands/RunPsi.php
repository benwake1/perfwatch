<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Support\ClickHouse;
use App\Support\Crux;
use App\Support\Psi;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

class RunPsi extends Command
{
    protected $signature = 'perf:psi {site? : Site id; all sites with PSI turned on when omitted} {--if-requested : Only sites someone clicked "Run tests now" for (run every minute by the scheduler)}';

    protected $description = 'Run Google PageSpeed Insights on each lab URL, for sites that have it turned on';

    public function handle(): int
    {
        if ($this->option('if-requested')) {
            $ids = Psi::takeRequested();
            if (! $ids) {
                return self::SUCCESS;
            }
            $sites = Site::whereKey($ids)->where('psi_enabled', true)->get();
        } elseif ($this->argument('site')) {
            $sites = Site::whereKey($this->argument('site'))->get();
        } else {
            $sites = Site::where('psi_enabled', true)->get();
        }

        $ch = ClickHouse::make();

        foreach ($sites as $site) {
            $key = Crux::keyFor($site);
            if (! $key) {
                $this->warn("{$site->name}: no Google API key (add one in Settings or the site's settings); skipping PSI.");

                continue;
            }

            $rows = [];
            foreach ($site->lab_urls ?? [] as $url) {
                foreach ($site->lab_devices ?: ['mobile'] as $device) {
                    $rows[] = $this->test($key, $site->id, $url, $device);
                }
            }

            // Insert per site so one slow site doesn't hold back the others' results.
            $ch->insert('lab_runs', $rows);
            $failed = count(array_filter($rows, fn ($r) => $r['error'] !== ''));
            $this->info(sprintf('%s: %d PSI results%s', $site->name, count($rows), $failed ? ", $failed failed" : ''));
        }

        return self::SUCCESS;
    }

    private function test(string $key, int $siteId, string $url, string $device): array
    {
        try {
            // A PSI run usually takes 10-30 seconds; Google gives up at about a minute.
            // PSI wants category repeated (category=performance&category=accessibility), not category[0]=...
            $query = http_build_query(['url' => $url, 'strategy' => $device === 'desktop' ? 'desktop' : 'mobile', 'key' => $key])
                .'&category=performance&category=accessibility';
            $response = Http::timeout(120)->get(Psi::ENDPOINT.'?'.$query);
        } catch (\Throwable $e) {
            return Psi::toRow($siteId, $url, $device, null, 'PageSpeed Insights request failed: '.$e->getMessage());
        }

        if ($response->failed()) {
            $error = Crux::explain($response->json('error') ?? [], $response->status(), Psi::API);
            $this->warn("PSI $url ($device): $error");

            return Psi::toRow($siteId, $url, $device, null, $error);
        }

        // Only the Lighthouse part; PSI's own CrUX field data duplicates the CrUX page.
        return Psi::toRow($siteId, $url, $device, $response->json('lighthouseResult'));
    }
}
