<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Changes that got worse but didn't alert, kept for a week so the status page
 * can show whether the alert rules are too strict. One entry per site and
 * metric (and lab URL), updated each hour it's still a near miss.
 */
class NearMisses
{
    public const CACHE = 'perf:regressions:near';

    public const KEEP_DAYS = 7;

    /** @param array<string, array{site: string, what: string, change: string, why: string}> $found keyed by a stable id */
    public static function record(array $found, ?int $now = null): void
    {
        $now ??= time();
        $all = self::all($now);
        foreach ($found as $id => $n) {
            $all[$id] = $n + ['first' => $all[$id]['first'] ?? $now, 'last' => $now];
        }
        Cache::put(self::CACHE, $all, now()->addDays(self::KEEP_DAYS));
    }

    /** Newest first, older than a week dropped. */
    public static function all(?int $now = null): array
    {
        $now ??= time();
        $all = array_filter((array) Cache::get(self::CACHE, []), fn ($n) => ($n['last'] ?? 0) >= $now - self::KEEP_DAYS * 86400);
        uasort($all, fn ($a, $b) => $b['last'] <=> $a['last']);

        return $all;
    }
}
