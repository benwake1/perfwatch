<?php

namespace App\Support;

use App\Models\Site;
use Illuminate\Support\Facades\Redis;

/**
 * Lab tests of competitor homepages, so a site's own lab results can be set
 * beside theirs. The rows go in lab_runs with source = 'competitor' (url is the
 * competitor's homepage) and every query for the site's own results leaves that
 * source out, so they never touch scores, alerts, budgets, reports or exports.
 */
class LabCompetitors
{
    public const SOURCE = 'competitor';

    /** Most competitors tested, because each adds a Lighthouse run per device per day. */
    public const MAX = 5;

    public const DAYS = 30;

    /** Homepages to test: the first MAX competitors, as origin => homepage URL. */
    public static function targets(Site $site): array
    {
        $out = [];
        foreach ($site->competitors ?? [] as $url) {
            $p = parse_url(trim((string) $url));
            if (! in_array($p['scheme'] ?? '', ['http', 'https'], true) || empty($p['host'])) {
                continue;
            }
            $origin = $p['scheme'].'://'.$p['host'].(isset($p['port']) ? ':'.$p['port'] : '');
            $out[strtolower($origin)] ??= $origin.'/';
        }

        return array_slice($out, 0, self::MAX, true);
    }

    public static function devices(Site $site): array
    {
        return $site->lab_competitors_desktop ? ['mobile', 'desktop'] : ['mobile'];
    }

    /** Queue the tests; nothing at all unless the site turned them on. Returns the jobs queued. */
    public static function queue(Site $site): int
    {
        if (! $site->lab_competitors) {
            return 0;
        }
        $n = 0;
        foreach (self::targets($site) as $url) {
            foreach (self::devices($site) as $device) {
                Redis::rpush(config('perf.lab_queue'), json_encode([
                    'site_id' => $site->id,
                    'url' => $url,
                    'device' => $device,
                    'runs' => 3,
                    'source' => self::SOURCE,
                    'throttling' => LabThrottling::current(),
                    'queued_at' => now()->toIso8601String(),
                ], JSON_UNESCAPED_SLASHES));
                $n++;
            }
        }

        return $n;
    }

    /**
     * The site's homepage against each competitor's, per device, tested the way
     * lab tests are done now: latest result for each, and a daily score for 30 days.
     *
     * @return array{enabled: bool, devices: array, competitors: array, rows: array, trend: array}
     */
    public static function compare(Site $site, ClickHouse $ch): array
    {
        $targets = self::targets($site);
        $own = strtolower(rtrim($site->origin, '/'));
        $rows = $ch->select("
            SELECT source, url, device, toString(toDate(run_at)) AS day, max(run_at) AS last_run,
                argMax(score, run_at) AS score, argMax(lcp, run_at) AS lcp, argMax(tbt, run_at) AS tbt,
                argMax(cls, run_at) AS cls, argMax(page_bytes, run_at) AS page_bytes
            FROM lab_runs
            WHERE site_id = {site:UInt32} AND error = '' AND score IS NOT NULL
              AND run_at >= now() - INTERVAL ".self::DAYS." DAY AND throttling = {method:String}
              AND ((source = 'competitor') OR (source = 'local' AND path = '/'))
            GROUP BY source, url, device, day
            ORDER BY day
        ", ['site' => $site->id, 'method' => LabThrottling::current()]);

        $latest = [];
        $trend = [];
        foreach ($rows as $r) {
            $p = parse_url($r['url']);
            $origin = strtolower(($p['scheme'] ?? 'https').'://'.($p['host'] ?? '').(isset($p['port']) ? ':'.$p['port'] : ''));
            $competitor = $r['source'] === self::SOURCE;
            if ($competitor && ! isset($targets[$origin])) {
                continue; // removed from the list since
            }
            if (! $competitor && $origin !== $own) {
                continue;
            }
            // Series keys have no dots, which chart libraries read as paths.
            $key = $competitor ? 'c'.array_search($origin, array_keys($targets), true) : 'you';
            $latest[$r['device']][$key] = $r; // days arrive in order, so the last one wins
            $trend[$r['device']][$r['day']][$key] = round((float) $r['score']);
        }

        $devices = [];
        $out = [];
        $series = [];
        foreach (self::devices($site) as $device) {
            $devices[] = $device;
            $keyed = ['you' => $site->origin];
            foreach (array_keys($targets) as $i => $origin) {
                $keyed["c$i"] = $origin;
            }
            foreach ($keyed as $key => $origin) {
                $r = $latest[$device][$key] ?? null;
                $out[] = [
                    'device' => $device, 'key' => $key, 'origin' => $origin, 'you' => $key === 'you',
                    'last_run' => $r['last_run'] ?? null,
                    'score' => isset($r['score']) ? round((float) $r['score']) : null,
                    'lcp' => $r['lcp'] ?? null, 'tbt' => $r['tbt'] ?? null, 'cls' => $r['cls'] ?? null,
                    'page_bytes' => isset($r['page_bytes']) ? (int) $r['page_bytes'] : null,
                ];
            }
            $series[$device] = collect($trend[$device] ?? [])->map(fn ($v, $day) => ['t' => $day] + $v)->values()->all();
        }

        return ['enabled' => (bool) $site->lab_competitors, 'devices' => $devices, 'competitors' => array_keys($targets),
            'rows' => $out, 'trend' => $series, 'method' => LabThrottling::current()];
    }
}
