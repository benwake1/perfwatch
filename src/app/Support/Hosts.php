<?php

namespace App\Support;

use Illuminate\Support\Facades\Redis;
use Illuminate\Validation\ValidationException;

/**
 * Which hosts a site's page views are counted from. A copy of the live database on
 * a staging server keeps the live snippet and key, so without this its page views
 * would land in the live numbers.
 *
 * Counted: the site's own host and its subdomains (www., shop.), and any host on the
 * site's "count these hosts" list. Left out: the staging hosts set for staging checks,
 * subdomains whose name says they aren't live (staging., dev., uat., demo.), and every
 * other domain (translators, scrapers, copies on an agency's server).
 */
class Hosts
{
    public const MAX_LIVE = 50;

    /** Days a left-out host is remembered for, so Site settings can offer to count it. */
    public const LEFT_OUT_DAYS = 7;

    /** Words that mark a subdomain as not live, alone or with a number or other words joined by - (staging2, uk-staging). */
    public const NOT_LIVE_WORDS = [
        'staging', 'stage', 'stg', 'dev', 'develop', 'development', 'uat', 'test', 'testing',
        'qa', 'preview', 'demo', 'sandbox', 'preprod', 'local',
    ];

    /**
     * Why a page view from this host isn't counted, or null when it is.
     *
     * @param  array  $site  from Site::lookup(): host, and optionally live_hosts and staging_hosts
     * @return 'staging'|'other'|null  staging: looks like the site's own non-live copy; other: a different site
     */
    public static function leftOut(string $host, array $site): ?string
    {
        $host = strtolower(rtrim($host, '.'));
        $own = $site['host'];
        if ($host === '') {
            return 'other';
        }
        if ($host === $own || self::listed($host, $site['live_hosts'] ?? [])) {
            return null;
        }
        if (in_array($host, $site['staging_hosts'] ?? [], true)) {
            return 'staging';
        }
        if (! str_ends_with($host, '.'.$own)) {
            return 'other';
        }
        $sub = substr($host, 0, -strlen($own) - 1);

        return self::notLive($sub) ? 'staging' : null;
    }

    /** Whether any label of a subdomain (or any part of one joined by -) is a word like staging or dev. */
    public static function notLive(string $sub): bool
    {
        foreach (preg_split('/[.-]/', $sub) as $part) {
            if (in_array(preg_replace('/\d+$/', '', $part), self::NOT_LIVE_WORDS, true)) {
                return true;
            }
        }

        return false;
    }

    /** On the list exactly, or under a *.example.com entry. */
    private static function listed(string $host, array $list): bool
    {
        foreach ($list as $entry) {
            if ($entry === $host || (str_starts_with($entry, '*.') && str_ends_with($host, substr($entry, 1)))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The "count these hosts" list from a textarea: one host per line, a full URL is
     * fine (only its host is kept), *.example.com for every subdomain.
     *
     * @return list<string>
     */
    public static function parse(string $text, string $field = 'live_hosts'): array
    {
        $out = [];
        foreach (preg_split('/[\s,]+/', strtolower($text)) as $line) {
            if ($line === '') {
                continue;
            }
            $host = str_contains($line, '//') ? (string) parse_url($line, PHP_URL_HOST) : preg_replace('#[/:].*$#', '', $line);
            $wild = str_starts_with($host, '*.');
            $bare = $wild ? substr($host, 2) : $host;
            if (! preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/', $bare)) {
                throw ValidationException::withMessages([$field => "\"$line\" isn't a host name. Use one like demo.example.com, or *.example.com for all of its subdomains."]);
            }
            $out[] = $host;
        }
        $out = array_values(array_unique($out));
        if (count($out) > self::MAX_LIVE) {
            throw ValidationException::withMessages([$field => 'Up to '.self::MAX_LIVE.' hosts.']);
        }

        return $out;
    }

    /** Remember a page view left out as a staging copy, by day, so Site settings can show it. At most 20 hosts a day. */
    public static function recordLeftOut(int $siteId, string $host, ?int $now = null): void
    {
        $key = self::key($siteId, $now ?? time());
        try {
            if (Redis::hexists($key, $host) || Redis::hlen($key) < 20) {
                Redis::hincrby($key, $host, 1);
                Redis::expire($key, (self::LEFT_OUT_DAYS + 1) * 86400);
            }
        } catch (\Throwable) {
            // Only a hint for the settings page; never fail ingest over it.
        }
    }

    /**
     * Hosts left out as staging copies in the last week, most page views first.
     *
     * @return list<array{host:string, views:int}>
     */
    public static function recentlyLeftOut(int $siteId, array $site = [], ?int $now = null): array
    {
        $now ??= time();
        $counts = [];
        try {
            for ($d = 0; $d < self::LEFT_OUT_DAYS; $d++) {
                foreach (Redis::hgetall(self::key($siteId, $now - $d * 86400)) ?: [] as $host => $n) {
                    $counts[$host] = ($counts[$host] ?? 0) + (int) $n;
                }
            }
        } catch (\Throwable) {
            return [];
        }
        // Hosts counted since (added to the list) drop out straight away.
        if ($site) {
            $counts = array_filter($counts, fn ($n, $host) => self::leftOut((string) $host, $site) !== null, ARRAY_FILTER_USE_BOTH);
        }
        arsort($counts);

        return array_map(fn ($host, $n) => ['host' => (string) $host, 'views' => $n], array_keys($counts), $counts);
    }

    private static function key(int $siteId, int $time): string
    {
        return "perf:left-out:$siteId:".gmdate('Ymd', $time);
    }
}
