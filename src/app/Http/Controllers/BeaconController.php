<?php

namespace App\Http\Controllers;

use App\Models\Site;
use App\Support\BeaconRow;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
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

    public function __invoke(Request $request)
    {
        $done = response('', 204)->withHeaders(self::CORS);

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

        $row = BeaconRow::build(
            $b,
            $site,
            (string) ($request->header('CF-IPCountry') ?? $request->header('X-Country') ?? ''),
            (string) $request->userAgent(),
        );
        if ($row === null) {
            return $done;
        }

        Redis::rpush(config('perf.beacon_queue'), json_encode($row, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));

        return $done;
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
            ] : null;
        });
    }
}
