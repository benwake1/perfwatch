<?php

namespace App\Console\Commands;

use App\Support\Geo;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use MaxMind\Db\Reader;
use Throwable;

/**
 * Downloads DB-IP's free country database (CC BY 4.0, updated monthly), so
 * sites not behind Cloudflare still get a country per page view.
 */
class UpdateGeo extends Command
{
    protected $signature = 'perf:geoip {--if-stale : Only download when the file is missing or over 32 days old}';

    protected $description = "Download DB-IP's free IP-to-country database (GEOIP=0 turns country lookup off)";

    public function handle(): int
    {
        if (! Geo::enabled()) {
            $this->info('Country lookup is off (GEOIP=0).');

            return self::SUCCESS;
        }
        $path = Geo::path();
        if ($this->option('if-stale') && is_file($path) && filemtime($path) > now()->subDays(32)->getTimestamp()) {
            return self::SUCCESS;
        }

        // DB-IP publishes early in the month; before then, last month's file is the newest.
        foreach ([now(), now()->subMonthNoOverflow()] as $month) {
            $url = 'https://download.db-ip.com/free/dbip-country-lite-'.$month->format('Y-m').'.mmdb.gz';
            try {
                $res = Http::timeout(120)->withUserAgent('PerfWatch')->get($url);
            } catch (Throwable $e) {
                $this->error("Couldn't reach DB-IP: ".$e->getMessage());

                return self::FAILURE;
            }
            if ($res->status() === 404) {
                continue;
            }
            if (! $res->successful()) {
                $this->error("DB-IP answered {$res->status()} for $url");

                return self::FAILURE;
            }

            $data = @gzdecode($res->body());
            if ($data === false || strlen($data) < 1_000_000) {
                $this->error('The download was not a valid database.');

                return self::FAILURE;
            }
            @mkdir(dirname($path), 0775, true);
            $tmp = $path.'.tmp';
            file_put_contents($tmp, $data);
            try {
                (new Reader($tmp))->get('8.8.8.8');
            } catch (Throwable $e) {
                @unlink($tmp);
                $this->error('The download was not a valid database: '.$e->getMessage());

                return self::FAILURE;
            }
            rename($tmp, $path);
            Geo::reset();
            $this->info('Saved '.basename($url, '.gz').' ('.round(strlen($data) / 1048576, 1).' MB).');

            return self::SUCCESS;
        }

        $this->error('No DB-IP country database found for this month or last.');

        return self::FAILURE;
    }
}
