<?php

namespace App\Support;

/**
 * Turns a raw rum.js beacon into a pageviews row. Pure PHP with no framework
 * calls, so it can be tested on its own.
 */
class BeaconRow
{
    /**
     * @param  array  $b  decoded beacon
     * @param  array  $site  ['id' => int, 'host' => 'example.com', 'templates' => [['name', 'pattern'], ...],
     *                       'keep_params' => ['utm_*', ...], 'conversions' => bool]
     * @return array|null  null when the beacon is not for this site
     */
    public static function build(array $b, array $site, string $country, string $userAgent, ?int $nowMs = null): ?array
    {
        $parts = parse_url((string) $b['url']);
        $host = $parts['host'] ?? '';
        // Drop beacons from hosts that are not this site (staging copies, translators, scrapers).
        if ($host === '' || ($host !== $site['host'] && ! str_ends_with($host, '.'.$site['host']))) {
            return null;
        }
        $path = $parts['path'] ?? '/';

        $num = fn ($k) => isset($b[$k]) && is_numeric($b[$k]) ? (float) $b[$k] : null;
        $str = fn ($k, $len = 300) => isset($b[$k]) && is_scalar($b[$k]) ? mb_substr((string) $b[$k], 0, $len) : '';

        $scriptUrl = self::withoutQuery($str('inp_script_url', 500));
        $timing = self::serverTiming($b['server_timing'] ?? null);
        $cache = self::cacheStatus($timing);
        // Sessions only exist to link page views to a conversion, so they're dropped unless the site tracks conversions.
        $sessions = ! empty($site['conversions']);
        $conversion = trim(mb_substr(preg_replace('/[^\p{L}\p{N} _.:-]/u', '', $str('cv', 60)), 0, 60));
        $scriptHost = (string) (parse_url($scriptUrl, PHP_URL_HOST) ?? '');
        $started = is_numeric($b['started'] ?? null) ? (int) $b['started'] : (int) (microtime(true) * 1000);
        // Clamp clocks that are wildly off.
        $now = $nowMs ?? (int) (microtime(true) * 1000);
        if (abs($now - $started) > 86_400_000) {
            $started = $now;
        }

        $row = [
            'site_id' => $site['id'],
            'pv_id' => mb_substr((string) $b['pv'], 0, 64),
            'started_at' => self::ts($started),
            'received_at' => self::ts($now),
            'url' => mb_substr(self::cleanUrl((string) $b['url'], $site['keep_params'] ?? []), 0, 1000),
            'path' => mb_substr($path, 0, 500),
            'template' => self::template($site['templates'], $path, $str('pt', 60)),
            'referrer_host' => (string) (parse_url($str('ref', 500), PHP_URL_HOST) ?? ''),
            'release' => $str('release', 100),
            'device' => in_array($b['device'] ?? '', ['mobile', 'tablet', 'desktop'], true) ? $b['device'] : 'desktop',
            'connection' => $str('conn', 10),
            'rtt' => $num('rtt'),
            'device_memory' => $num('mem'),
            'cpu_cores' => $num('cpu'),
            'country' => strtoupper(substr($country, 0, 2)),
            'currency' => self::currency($b['cur'] ?? null),
            'browser' => self::browser($userAgent),
            'nav_type' => $str('nav', 30),
            // From <meta name="page-cacheable">: can this page come from the full-page cache?
            'cacheable' => match ($b['pc'] ?? '') { '1', 1, true => 'cacheable', '0', 0, false => 'not cacheable', default => '' },
            'cdn_cache' => $cache['cdn'],
            'server_cache' => $cache['server'],
            'sample_rate' => $num('sample') ?? 1,
            'js_errors' => min(65535, (int) ($b['errors'] ?? 0)),

            'ttfb' => $num('ttfb'),
            'fcp' => $num('fcp'),
            'lcp' => $num('lcp'),
            'cls' => $num('cls'),
            'inp' => $num('inp'),

            'lcp_element' => $str('lcp_el'),
            'lcp_resource' => self::withoutQuery($str('lcp_url', 500)),
            'lcp_ttfb' => $num('lcp_ttfb'),
            'lcp_load_delay' => $num('lcp_load_delay'),
            'lcp_load_time' => $num('lcp_load_time'),
            'lcp_render_delay' => $num('lcp_render_delay'),

            'cls_element' => $str('cls_el'),

            'inp_element' => $str('inp_el'),
            'inp_type' => $str('inp_type', 20),
            'inp_time' => $num('inp_time'),
            'inp_load_state' => $str('inp_load_state', 20),
            'inp_input_delay' => $num('inp_input_delay'),
            'inp_processing' => $num('inp_processing'),
            'inp_presentation' => $num('inp_presentation'),
            'inp_script_total' => $num('inp_script_total'),
            'inp_script_url' => $scriptUrl,
            'inp_script_host' => $scriptHost,
            'inp_script_fn' => $str('inp_script_fn', 200),
            'inp_script_invoker' => $str('inp_script_invoker', 200),
            'inp_script_dur' => $num('inp_script_dur'),
            'inp_script_subpart' => $str('inp_script_subpart', 30),
            'inp_third_party' => ($scriptHost !== '' && $scriptHost !== $host
                && ! str_ends_with($scriptHost, '.'.$site['host'])) ? 1 : 0,

            'server_timing' => $timing ? mb_substr(json_encode($timing, JSON_UNESCAPED_SLASHES), 0, 2000) : '',

            'session_id' => $sessions && preg_match('/^[A-Za-z0-9-]{8,64}$/', $str('sid', 64)) ? $str('sid', 64) : '',
            'landing' => $sessions && ! empty($b['land']) ? 1 : 0,
            'conversion' => $conversion,
            'conversion_value' => $conversion !== '' && $num('cvv') !== null && abs($num('cvv')) < 1e12 ? $num('cvv') : null,
            // The value's currency; the page's currency when the page didn't say.
            'conversion_currency' => $conversion !== '' && $num('cvv') !== null ? (self::currency($b['cvc'] ?? null) ?: self::currency($b['cur'] ?? null)) : '',
        ];

        return $row;
    }

    /**
     * The page URL with only the query parameters the site keeps. Anything else
     * (emails, reset tokens, order numbers, search terms) never reaches storage.
     * Patterns are names with * as a wildcard; a lone * keeps everything.
     */
    public static function cleanUrl(string $url, array $keep): string
    {
        $url = strtok($url, '#') ?: '';
        $q = strpos($url, '?');
        if ($q === false) {
            return $url;
        }
        $base = substr($url, 0, $q);
        $kept = [];
        foreach (explode('&', substr($url, $q + 1)) as $pair) {
            if ($pair === '') {
                continue;
            }
            $name = urldecode(explode('=', $pair, 2)[0]);
            foreach ($keep as $pattern) {
                if (fnmatch(strtolower(trim((string) $pattern)), strtolower($name))) {
                    $kept[] = $pair;
                    break;
                }
            }
        }

        return $kept ? $base.'?'.implode('&', $kept) : $base;
    }

    /** A three-letter ISO 4217 code such as GBP, or '' for anything else. */
    public static function currency(mixed $code): string
    {
        $code = is_string($code) ? strtoupper(trim($code)) : '';

        return preg_match('/^[A-Z]{3}$/', $code) ? $code : '';
    }

    /** Resource and script URLs lose their query string: it's usually a cache-buster or a signed token. */
    public static function withoutQuery(string $url): string
    {
        return $url === '' ? '' : (string) strtok(strtok($url, '#'), '?');
    }

    /** Server-Timing entries from the beacon as [['n' => name, 'd' => ms, 's' => description], ...]. */
    public static function serverTiming(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }
        $out = [];
        foreach (array_slice($raw, 0, 10) as $e) {
            if (! is_array($e) || ! isset($e['n']) || ! is_scalar($e['n'])) {
                continue;
            }
            $entry = ['n' => mb_substr((string) $e['n'], 0, 60), 'd' => isset($e['d']) && is_numeric($e['d']) ? (float) $e['d'] : null];
            if (isset($e['s']) && is_scalar($e['s']) && $e['s'] !== '') {
                $entry['s'] = mb_substr((string) $e['s'], 0, 40);
            }
            $out[] = $entry;
        }

        return $out;
    }

    /** Server-Timing names that carry a CDN's cache result, lower case. */
    public const CDN_NAMES = ['cfcachestatus', 'cf-cache-status', 'cf_cache_status', 'cf-cache', 'cdn-cache', 'cdn_cache', 'cdn-cache-status', 'cdn'];

    /** Server-Timing names that carry Varnish's or the app's full-page cache result. */
    public const SERVER_NAMES = ['cache', 'varnish', 'fpc', 'page-cache', 'page_cache', 'pagecache', 'x-cache', 'origin-cache', 'magento-cache'];

    /**
     * hit / stale / miss / bypass for the CDN and for the server cache, from
     * entries like `cdn-cache;desc=HIT` or `varnish;desc=MISS`. '' when the page
     * didn't say. A description can also be the name itself (`cache-hit`).
     */
    public static function cacheStatus(array $timing): array
    {
        $out = ['cdn' => '', 'server' => ''];
        foreach ($timing as $e) {
            $name = strtolower((string) $e['n']);
            $desc = strtolower((string) ($e['s'] ?? ''));
            // "cache-hit" / "cache_miss" style: the status is in the name.
            if ($desc === '' && preg_match('/^(.*?)[-_](hit|miss|stale|bypass|pass)$/', $name, $m)) {
                [$name, $desc] = [$m[1], $m[2]];
            }
            $layer = in_array($name, self::CDN_NAMES, true) ? 'cdn' : (in_array($name, self::SERVER_NAMES, true) ? 'server' : null);
            if ($layer === null || $out[$layer] !== '') {
                continue;
            }
            $out[$layer] = self::normaliseCache($desc);
        }

        return $out;
    }

    public static function normaliseCache(string $desc): string
    {
        $d = strtolower(trim($desc, " \"'"));

        return match (true) {
            $d === '' => '',
            str_contains($d, 'stale') || str_contains($d, 'expired') || str_contains($d, 'revalidated') || str_contains($d, 'updating') => 'stale',
            str_contains($d, 'hit') => 'hit',
            str_contains($d, 'miss') => 'miss',
            in_array($d, ['bypass', 'dynamic', 'pass', 'no-cache', 'uncacheable', 'none', 'private'], true) => 'bypass',
            default => '',
        };
    }

    /** Milliseconds since epoch to a UTC DateTime64(3) string. */
    public static function ts(int $ms): string
    {
        return gmdate('Y-m-d H:i:s', intdiv($ms, 1000)).sprintf('.%03d', $ms % 1000);
    }

    /**
     * Page type for a URL path: the site's own template rules win, then the
     * page type the page declares (meta tag / data attribute / global), then
     * an automatic grouping of the URL.
     */
    public static function template(array $templates, string $path, string $declared = ''): string
    {
        foreach ($templates as $t) {
            if (self::matches($t['pattern'], $path)) {
                return $t['name'];
            }
        }

        $declared = trim($declared);
        if ($declared !== '') {
            return $declared;
        }

        return self::autoGroup($path);
    }

    /**
     * Group URLs without any setup: "/" is Home, and deeper paths collapse to
     * their first segment, so /products/red-shoe-42 becomes "/products/*".
     * Single-segment paths that look like ids or dated slugs collapse too.
     */
    public static function autoGroup(string $path): string
    {
        $segments = array_values(array_filter(explode('/', strtolower($path)), fn ($s) => $s !== ''));
        if (! $segments) {
            return 'Home';
        }

        $first = $segments[0];
        if (preg_match('/^(\d+|[0-9a-f-]{16,}|\d{4}-\d{2}(-\d{2})?)$/', $first)) {
            return '/*';
        }
        // Language or region prefixes such as /en/ or /en-gb/ are kept as part of the group.
        if (preg_match('/^[a-z]{2}(-[a-z]{2})?$/', $first) && count($segments) > 1) {
            return count($segments) > 2 ? "/$first/{$segments[1]}/*" : "/$first/{$segments[1]}";
        }

        return count($segments) > 1 ? "/$first/*" : "/$first";
    }

    /** Glob on the path (* within a segment, ** across segments), or a regex when the pattern starts with ~. */
    public static function matches(string $pattern, string $path): bool
    {
        if (str_starts_with($pattern, '~')) {
            return @preg_match('~'.str_replace('~', '\\~', substr($pattern, 1)).'~', $path) === 1;
        }

        $regex = preg_quote($pattern, '#');
        $regex = str_replace(['\\*\\*', '\\*'], ['.*', '[^/]*'], $regex);

        return preg_match('#^'.$regex.'/?$#', $path) === 1;
    }

    public static function browser(string $ua): string
    {
        return match (true) {
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'SamsungBrowser') => 'Samsung',
            str_contains($ua, 'OPR/') => 'Opera',
            str_contains($ua, 'Firefox/') => 'Firefox',
            str_contains($ua, 'Chrome/') || str_contains($ua, 'CriOS') => 'Chrome',
            str_contains($ua, 'Safari/') => 'Safari',
            default => 'Other',
        };
    }
}
