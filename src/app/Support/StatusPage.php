<?php

namespace App\Support;

use App\Models\Site;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The public status page: what a site's visitors may see of its uptime checks.
 * Only uptime numbers for the one site. No URLs, error text or internals.
 */
class StatusPage
{
    public const CACHE_SECONDS = 60;

    public const DAYS = 90;

    /** Detail strip for the last 24 hours: 15-minute blocks. */
    public const DETAIL_BUCKET = 900;

    public static function newSlug(): string
    {
        return Str::lower(Str::random(24));
    }

    /** The site behind a slug, only while its page is switched on. */
    public static function find(string $slug): ?Site
    {
        return Site::where('status_page_slug', $slug)->where('status_page_enabled', true)->first();
    }

    public static function forget(Site $site): void
    {
        Cache::forget("statuspage:{$site->id}");
    }

    /** Cached for a minute: the page is public and not worth a ClickHouse query per visitor. */
    public static function data(Site $site, ?ClickHouse $ch = null): array
    {
        return Cache::remember("statuspage:{$site->id}", self::CACHE_SECONDS, fn () => self::build($site, $ch));
    }

    public static function build(Site $site, ?ClickHouse $ch = null): array
    {
        $ch ??= ClickHouse::make();
        $p = ['site' => $site->id];
        $ms = (bool) $site->status_page_response_times;
        $now = time();

        $avail = $ch->select('
            SELECT countIf(checked_at >= now() - INTERVAL 1 DAY) AS n1, countIf(ok AND checked_at >= now() - INTERVAL 1 DAY) AS ok1,
                   countIf(checked_at >= now() - INTERVAL 7 DAY) AS n7, countIf(ok AND checked_at >= now() - INTERVAL 7 DAY) AS ok7,
                   countIf(checked_at >= now() - INTERVAL 30 DAY) AS n30, countIf(ok AND checked_at >= now() - INTERVAL 30 DAY) AS ok30,
                   count() AS n90, countIf(ok) AS ok90,
                   quantileIf(0.5)(ms, ok AND checked_at >= now() - INTERVAL 1 DAY) AS median1
            FROM uptime_checks WHERE site_id = {site:UInt32} AND checked_at >= now() - INTERVAL 90 DAY', $p)[0] ?? [];
        $pct = fn ($ok, $n) => (int) $n ? round(100 * (int) $ok / (int) $n, 3) : null;

        $blocks = fn (int $bucket, int $span) => self::blocks($ch, $site, $bucket, $span, $ms, $now);

        $incidents = array_map(fn ($o) => [
            'start' => self::iso($o['start']),
            'end' => $o['end'] ? self::iso($o['end']) : null,
            'seconds' => $o['seconds'],
        ], array_slice(Uptime::outages($site, $ch, $now - self::DAYS * 86400, $now + 60), 0, 25));

        [$state, $label] = self::state($site, $now);

        return [
            'title' => $site->status_page_title ?: $site->name,
            'state' => $state,
            'label' => $label,
            'checked_at' => $site->uptime_checked_at?->copy()->utc()->toIso8601String(),
            'generated_at' => gmdate('c', $now),
            'uptime' => ['24h' => $pct($avail['ok1'] ?? 0, $avail['n1'] ?? 0), '7d' => $pct($avail['ok7'] ?? 0, $avail['n7'] ?? 0),
                '30d' => $pct($avail['ok30'] ?? 0, $avail['n30'] ?? 0), '90d' => $pct($avail['ok90'] ?? 0, $avail['n90'] ?? 0)],
            'median_ms' => $ms && is_numeric($avail['median1'] ?? null) && (int) ($avail['ok1'] ?? 0) ? (int) round($avail['median1']) : null,
            'show_response_times' => $ms,
            'days' => $blocks(86400, self::DAYS * 86400),
            'hours' => $blocks(self::DETAIL_BUCKET, 86400),
            'incidents' => $incidents,
            'indexable' => (bool) $site->status_page_indexable,
        ];
    }

    /**
     * Current state from the checks the monitor already made.
     * down: two failed checks in a row. degraded: one failed check since the last good one.
     * unknown: checks are off, haven't started, or have stopped arriving.
     *
     * @return array{0: string, 1: string}
     */
    public static function state(Site $site, int $now): array
    {
        $checked = $site->uptime_checked_at?->getTimestamp();
        $stale = max(900, 3 * 60 * (int) ($site->uptime_interval ?: 5));
        if (! $site->uptime_enabled || ! $checked || $now - $checked > $stale || ! $site->uptime_state) {
            return ['unknown', 'No recent checks'];
        }
        if ($site->uptime_state === 'down') {
            return ['down', 'Not responding'];
        }

        return (int) $site->uptime_fails > 0 ? ['degraded', 'Some checks are failing'] : ['up', 'All systems operational'];
    }

    /**
     * Fixed blocks covering the whole span up to now, epoch-aligned in UTC,
     * oldest first: null where nothing was checked.
     */
    private static function blocks(ClickHouse $ch, Site $site, int $bucket, int $span, bool $ms, int $now): array
    {
        $rows = $ch->select('
            SELECT toStartOfInterval(checked_at, INTERVAL {bucket:UInt32} SECOND) AS t, count() AS checks, countIf(NOT ok) AS failed, round(avgIf(ms, ok)) AS avg_ms
            FROM uptime_checks WHERE site_id = {site:UInt32} AND checked_at >= {from:DateTime}
            GROUP BY t', ['site' => $site->id, 'bucket' => $bucket, 'from' => gmdate('Y-m-d H:i:s', $now - $span)]);
        $by = [];
        foreach ($rows as $r) {
            $by[Carbon::parse($r['t'], 'UTC')->getTimestamp()] = $r;
        }
        $out = [];
        for ($t = intdiv($now - $span, $bucket) * $bucket + $bucket; $t <= intdiv($now, $bucket) * $bucket; $t += $bucket) {
            $r = $by[$t] ?? null;
            $checks = (int) ($r['checks'] ?? 0);
            $failed = (int) ($r['failed'] ?? 0);
            $out[] = [
                't' => gmdate('Y-m-d\TH:i:s\Z', $t),
                'checks' => $checks,
                'failed' => $failed,
                'uptime' => $checks ? round(100 * ($checks - $failed) / $checks, 2) : null,
                'avg_ms' => $ms && $r && is_numeric($r['avg_ms']) ? (int) $r['avg_ms'] : null,
            ];
        }

        return $out;
    }

    private static function iso(string $chTime): string
    {
        return Carbon::parse($chTime, 'UTC')->toIso8601String();
    }
}
