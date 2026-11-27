<?php

namespace App\Http\Controllers;

use App\Models\Site;
use App\Support\ClickHouse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * GET /api/rum-status?key=<public key>: whether page views are arriving, for
 * plugins such as the Magento module to show next to their settings. The key is
 * public (it's in every page's source), so this says no more than a visitor
 * could see: yes or no, and when the last page view came in, to the minute.
 * No counts, pages or settings.
 */
class RumStatusController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $key = (string) $request->query('key', '');
        $site = preg_match('/^[A-Za-z0-9_-]{1,64}$/', $key) ? Site::lookup($key) : null;
        if (! $site) {
            return $this->json(['site' => false], 404);
        }

        $last = Cache::remember("perf:rum-status:{$site['id']}", 60, function () use ($site) {
            $row = ClickHouse::make()->select('
                SELECT count() AS n, max(received_at) AS last FROM pageviews
                WHERE site_id = {site:UInt32} AND received_at >= now() - INTERVAL 1 DAY
            ', ['site' => $site['id']])[0] ?? [];

            return (int) ($row['n'] ?? 0) > 0 ? (string) $row['last'] : null;
        });

        return $this->json([
            'site' => true,
            'receiving' => $last !== null,
            // Within the last day; older than that reads as not receiving.
            'last_seen' => $last !== null ? Carbon::parse($last, 'UTC')->startOfMinute()->toIso8601ZuluString() : null,
        ]);
    }

    private function json(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status)->withHeaders([
            'Cache-Control' => 'public, max-age=60',
            'Access-Control-Allow-Origin' => '*',
        ]);
    }
}
