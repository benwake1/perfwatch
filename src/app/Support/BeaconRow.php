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
     * @param  array  $site  ['id' => int, 'host' => 'example.com', 'templates' => [['name', 'pattern'], ...]]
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

        $scriptUrl = $str('inp_script_url', 500);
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
            'url' => mb_substr(strtok((string) $b['url'], '#'), 0, 1000),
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
            'browser' => self::browser($userAgent),
            'nav_type' => $str('nav', 30),
            // From <meta name="page-cacheable">: can this page come from the full-page cache?
            'cacheable' => match ($b['pc'] ?? '') { '1', 1, true => 'cacheable', '0', 0, false => 'not cacheable', default => '' },
            'sample_rate' => $num('sample') ?? 1,
            'js_errors' => min(65535, (int) ($b['errors'] ?? 0)),

            'ttfb' => $num('ttfb'),
            'fcp' => $num('fcp'),
            'lcp' => $num('lcp'),
            'cls' => $num('cls'),
            'inp' => $num('inp'),

            'lcp_element' => $str('lcp_el'),
            'lcp_resource' => $str('lcp_url', 500),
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

            'server_timing' => isset($b['server_timing']) && is_array($b['server_timing'])
                ? mb_substr(json_encode($b['server_timing']), 0, 2000) : '',
        ];

        return $row;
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
