<?php

namespace App\Support;

use App\Models\Site;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Is data still arriving? Beacons wait in Redis until perf:flush moves them
 * into ClickHouse, so a stopped scheduler, a stuck lock or ClickHouse being
 * down all look the same from the dashboard: the numbers just stop moving.
 * This notices, so the app can say so instead.
 */
class Ingest
{
    public const LAST_FLUSH_KEY = 'perf:flush:last_ok';

    /** perf:flush runs every 10 seconds; two minutes without one is a real problem, not a slow run. */
    public const STALE_AFTER = 120;

    /** perf:flush calls this after every run that worked, including ones with nothing to move. */
    public static function markFlushed(?int $now = null): void
    {
        Redis::set(self::LAST_FLUSH_KEY, $now ?? time());
    }

    /**
     * @return array{ok: bool, problem: ?string, lastFlush: ?int, secondsSince: ?int, queued: ?int}
     */
    public static function status(?int $now = null): array
    {
        $now ??= time();
        try {
            $last = Redis::get(self::LAST_FLUSH_KEY);
            $queued = (int) Redis::llen(config('perf.beacon_queue'));
        } catch (Throwable) {
            return ['ok' => false, 'problem' => 'Redis can’t be reached, so page views from visitors are being lost.',
                'lastFlush' => null, 'secondsSince' => null, 'queued' => null];
        }
        $last = $last === null ? null : (int) $last;
        $since = $last === null ? null : max(0, $now - $last);

        $problem = null;
        if ($last === null && $queued > 0) {
            $problem = 'Page views are waiting in Redis but have never been moved into ClickHouse. Is the scheduler running?';
        } elseif ($since !== null && $since > self::STALE_AFTER) {
            $problem = 'Page views haven’t been moved into ClickHouse for '.self::ago($since).
                ($queued > 0 ? ", and $queued are waiting." : '.').' Check the scheduler and ClickHouse.';
        }

        return ['ok' => $problem === null, 'problem' => $problem, 'lastFlush' => $last, 'secondsSince' => $since, 'queued' => $queued];
    }

    /**
     * A site that usually sends page views but has gone quiet: the snippet may
     * have been removed, blocked or broken by a release. Null when all is well
     * or the site is too quiet to tell.
     *
     * @return array{lastSeen: string, hours: float, expected: int}|null
     */
    public static function siteSilence(Site $site, ?int $now = null): ?array
    {
        return Cache::remember("perf:silence:{$site->id}", 60, function () use ($site, $now) {
            $now ??= time();
            try {
                $row = ClickHouse::make()->select('
                    SELECT count() AS views, toUnixTimestamp(max(received_at)) AS last
                    FROM pageviews
                    WHERE site_id = {site:UInt32} AND started_at >= now() - INTERVAL 7 DAY
                ', ['site' => $site->id])[0] ?? null;
            } catch (Throwable) {
                return null;
            }

            return self::silence((int) ($row['views'] ?? 0), (int) ($row['last'] ?? 0), $now);
        });
    }

    /**
     * Quiet for an hour or more, when the last week's rate says at least ten
     * page views should have arrived by now.
     */
    public static function silence(int $weekViews, int $last, int $now): ?array
    {
        if ($weekViews === 0 || $last === 0) {
            return null;
        }
        $gap = $now - $last;
        $expected = (int) floor($weekViews / (7 * 86400) * $gap);
        if ($gap < 3600 || $expected < 10) {
            return null;
        }

        return ['lastSeen' => gmdate('Y-m-d H:i', $last), 'hours' => round($gap / 3600, 1), 'expected' => $expected];
    }

    private static function ago(int $seconds): string
    {
        return match (true) {
            $seconds < 5400 => round($seconds / 60).' minutes',
            $seconds < 172800 => round($seconds / 3600).' hours',
            default => round($seconds / 86400).' days',
        };
    }
}
