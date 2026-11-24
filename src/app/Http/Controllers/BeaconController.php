<?php

namespace App\Http\Controllers;

use App\Models\Site;
use App\Support\BeaconRow;
use App\Support\ClientIp;
use App\Support\Exclude;
use App\Support\Geo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Redis;

/**
 * Receives one page-view beacon from rum.js, normalises it into a warehouse
 * row and pushes it onto a Redis list. perf:flush moves the list into
 * ClickHouse in batches, so this request stays cheap.
 */
class BeaconController extends Controller
{
    public const CORS = [
        'Access-Control-Allow-Origin' => '*',
        'Access-Control-Allow-Methods' => 'POST, OPTIONS',
        'Access-Control-Allow-Headers' => 'Content-Type',
        'Access-Control-Max-Age' => '86400',
    ];

    /** Beacons accepted per IP per minute. One visitor sends one per page view, so this only stops floods. */
    public const PER_IP_PER_MINUTE = 120;

    public function __invoke(Request $request)
    {
        $done = response('', 204)->withHeaders(self::CORS);

        // Over the limit: drop it quietly. A 429 would only show up as errors in visitors' consoles.
        // The visitor's own address, not the Cloudflare edge shared by many visitors (and not a header anyone can send).
        $ip = ClientIp::of($request);
        if (! RateLimiter::attempt('beacon:'.$ip, self::PER_IP_PER_MINUTE, fn () => true, 60)) {
            return $done;
        }

        if (self::isTestBrowser((string) $request->userAgent())) {
            return $done;
        }

        $raw = $request->getContent();
        if ($raw === '' || strlen($raw) > 32_000) {
            return $done;
        }

        $b = json_decode($raw, true);
        if (! is_array($b) || empty($b['key']) || empty($b['pv']) || empty($b['url'])) {
            return $done;
        }

        $site = $this->site((string) $b['key']);
        if (! $site) {
            return $done;
        }
        // The site's own exclusions: the owner's office, a monitoring service.
        if (isset($site['exclude']) && Exclude::matches($site['exclude'], $ip, (string) $request->userAgent())) {
            return $done;
        }

        $row = BeaconRow::build(
            $b,
            $site,
            // Cloudflare's header when there is one, else DB-IP's database. Only the country is kept, never the address.
            self::country($request, $ip),
            (string) $request->userAgent(),
        );
        if ($row === null) {
            return $done;
        }
        // perf:flush splits these off into the errors table.
        $row['_errors'] = BeaconRow::errors($b, $row, $site);

        Redis::rpush(config('perf.beacon_queue'), json_encode($row, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));

        return $done;
    }

    /** XX is Cloudflare's "unknown" and T1 its Tor code; both mean no country. */
    public static function country(Request $request, string $ip): string
    {
        $header = strtoupper(trim((string) ($request->header('CF-IPCountry') ?? $request->header('X-Country') ?? '')));
        if (preg_match('/^[A-Z]{2}$/', $header) && $header !== 'XX' && $header !== 'T1') {
            return $header;
        }

        return Geo::country($ip);
    }

    /**
     * Lab tools load the page like a visitor and run rum.js, but their numbers aren't
     * real visits: Lighthouse grows the viewport for its full-page screenshot, which
     * makes LCP land 20-50 s late. Our lab worker marks itself as PerfWatch-Lab;
     * Google PSI says Chrome-Lighthouse; WebPageTest says PTST.
     */
    public static function isTestBrowser(string $userAgent): bool
    {
        return (bool) preg_match('/PerfWatch-Lab|Chrome-Lighthouse|HeadlessChrome|\bPTST\//i', $userAgent);
    }

    /** Site lookup by public key, cached for a minute so ingest skips Postgres. */
    private function site(string $key): ?array
    {
        return Cache::remember("perf:site:$key", 60, function () use ($key) {
            $site = Site::with('templates')->where('public_key', $key)->first();

            return $site ? [
                'id' => $site->id,
                'host' => preg_replace('/^www\./', '', $site->host()),
                'templates' => $site->templates->map->only(['name', 'pattern'])->all(),
                'keep_params' => $site->query_params ?? [],
                'conversions' => (bool) $site->conversions_enabled,
                'exclude' => Exclude::compile($site->exclude ?? []),
            ] : null;
        });
    }
}
