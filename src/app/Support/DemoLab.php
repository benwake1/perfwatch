<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Made-up lab runs with a debug timeline for the demo site, so the filmstrip,
 * waterfall, fonts and console views have something to show without running
 * Lighthouse against a site that doesn't exist.
 */
class DemoLab
{
    /** @return array{0: array, 1: array} lab_runs rows and lab_debug rows */
    public static function rows(int $siteId, string $base, int $now): array
    {
        $runs = [];
        $debug = [];
        $pages = [['/', 'Home', 'img.home-banner'], ['/products/runner-1', 'Runner 1', 'img.product-hero']];
        foreach ($pages as [$path, $title, $lcpEl]) {
            foreach (['mobile', 'desktop'] as $device) {
                // A run a day for the last five days: product pages got a slow gallery script two runs ago.
                for ($day = 4; $day >= 0; $day--) {
                    $runAt = gmdate('Y-m-d H:i:s', $now - $day * 86400 - 3600);
                    $slow = $path !== '/' && $day >= 2;
                    $mobile = $device === 'mobile';
                    $lcp = ($mobile ? 3100 : 1500) + ($slow ? 900 : 0) + mt_rand(-150, 150);
                    $id = (string) Str::uuid();
                    // The slow gallery script is also 700 KB of JavaScript.
                    $weight = ['html' => 42_000, 'js' => 610_000 + ($slow ? 700_000 : 0), 'css' => 88_000, 'img' => 640_000 + mt_rand(-20_000, 20_000),
                        'font' => 70_000, 'media' => 0, 'other' => 12_000];
                    $runs[] = [
                        'site_id' => $siteId, 'run_at' => $runAt, 'url' => $base.$path, 'path' => $path, 'device' => $device, 'runs' => 1,
                        'score' => $mobile ? ($slow ? 58 : 71) : ($slow ? 84 : 93), 'a11y_score' => 92,
                        'fcp' => $mobile ? 1800 : 700, 'lcp' => $lcp, 'cls' => 0.04, 'tbt' => $slow ? 420 : 180, 'ttfb' => 320, 'speed_index' => $mobile ? 3000 : 1300,
                        'page_bytes' => array_sum($weight), 'requests' => 18 + ($slow ? 4 : 0), 'weight_by_type' => json_encode($weight), 'lcp_element' => $lcpEl,
                        'opportunities' => json_encode([['id' => 'render-blocking-insight', 'title' => 'Render-blocking requests', 'savings_ms' => 450]]),
                        'a11y_issues' => '[]', 'error' => '', 'source' => 'local', 'run_id' => $id,
                    ];
                    $debug[] = ['site_id' => $siteId, 'run_id' => $id, 'run_at' => $runAt,
                        'data' => json_encode(self::debug($base, $path, $title, $lcpEl, $mobile, $slow)), 'report' => ''];
                }
            }
        }

        return [$runs, $debug];
    }

    /** One timeline in the shape lab-worker/extract.js produces. */
    private static function debug(string $base, string $path, string $title, string $lcpEl, bool $mobile, bool $slow): array
    {
        [$w, $h] = $mobile ? [412, 823] : [1350, 940];
        // Observed (unthrottled) times, so faster than the scored numbers.
        $t = ['fcp' => 420, 'lcp' => $slow ? 1350 : 780, 'dcl' => 610, 'load' => $slow ? 1700 : 1150];
        $t['end'] = $t['load'] + 200;
        $t['speedIndex'] = 650;
        $hero = ['top' => 120, 'left' => 0, 'width' => $w, 'height' => (int) round($w * 0.62)];

        $images = [self::frame($w, $h, 0, $title, $hero), self::frame($w, $h, 1, $title, $hero), self::frame($w, $h, 2, $title, $hero), self::frame($w, $h, 3, $title, $hero)];
        $frames = [];
        foreach (range(0, 9) as $i) {
            $ms = round(($i + 1) * $t['end'] / 10);
            $frames[] = ['t' => $ms, 'img' => $ms < $t['fcp'] ? 0 : ($ms < $t['lcp'] - 150 ? 1 : ($ms < $t['lcp'] ? 2 : 3))];
        }

        $req = fn ($url, $type, $start, $end, $bytes, $extra = []) => $extra + ['url' => $url, 'type' => $type, 'mime' => '', 'start' => $start, 'end' => $end, 'bytes' => $bytes, 'size' => $bytes,
            'status' => 200, 'priority' => 'High', 'protocol' => 'h2', 'firstParty' => str_starts_with($url, $base), 'blocking' => false, 'preload' => false];
        $heroUrl = $path === '/' ? "$base/media/banner.webp" : "$base/media/product-1.jpg";
        $requests = [
            $req($base.$path, 'Document', 0, 330, 18_000, ['priority' => 'VeryHigh']),
            $req("$base/static/css/styles.css", 'Stylesheet', 345, 470, 42_000, ['blocking' => true, 'priority' => 'VeryHigh']),
            $req('https://cdn.consent-vendor.example/cmp.js', 'Script', 350, 520, 61_000, ['blocking' => true]),
            $req("$base/static/fonts/brand-regular.woff2", 'Font', 480, 690, 24_000, ['preload' => true]),
            $req("$base/static/fonts/brand-bold.woff2", 'Font', 520, 910, 26_000),
            $req("$base/static/js/app.js", 'Script', 500, 760, 180_000, ['priority' => 'Low']),
            $req($heroUrl, 'Image', $slow ? 880 : 540, $slow ? 1290 : 740, 210_000, ['priority' => $slow ? 'Low' : 'High']),
            $req("$base/static/js/gallery.js", 'Script', 760, $slow ? 1240 : 900, $slow ? 260_000 : 40_000, ['priority' => 'Low']),
            $req('https://tags.ab-test.example/t.js', 'Script', 790, 1010, 34_000, ['firstParty' => false]),
            $req("$base/media/banner-old.webp", 'Image', 820, 870, 0, ['status' => 404]),
            $req("$base/api/basket", 'Fetch', 950, 1080, 1_200),
            $req('https://widget.chat-vendor.example/w.js', 'Script', 1100, 1420, 95_000, ['priority' => 'Low']),
        ];
        usort($requests, fn ($a, $b) => $a['start'] <=> $b['start']);
        $fonts = array_values(array_map(fn ($r) => ['url' => $r['url'], 'start' => $r['start'], 'end' => $r['end'], 'bytes' => $r['bytes'], 'preload' => $r['preload'],
            'firstParty' => $r['firstParty'], 'displaySavings' => str_contains($r['url'], 'bold') ? 380 : null], array_filter($requests, fn ($r) => $r['type'] === 'Font')));

        return [
            'v' => 1, 'lighthouse' => '13.6.0', 'throttling' => 'simulate', 'viewport' => ['width' => $w, 'height' => $h], 'timings' => $t,
            'frames' => $frames, 'final' => 3, 'images' => $images,
            'lcp' => ['selector' => "main > $lcpEl", 'label' => $title, 'snippet' => '<img class="'.substr(strrchr($lcpEl, '.'), 1).'" src="…">', 'rect' => $hero,
                'phases' => [
                    ['part' => 'timeToFirstByte', 'label' => 'Time to first byte', 'ms' => 330],
                    ['part' => 'resourceLoadDelay', 'label' => 'Resource load delay', 'ms' => $slow ? 550 : 210],
                    ['part' => 'resourceLoadDuration', 'label' => 'Resource load duration', 'ms' => $slow ? 410 : 200],
                    ['part' => 'elementRenderDelay', 'label' => 'Element render delay', 'ms' => $t['lcp'] - 330 - ($slow ? 960 : 410)],
                ], 'url' => $heroUrl],
            'requests' => $requests,
            'fonts' => $fonts,
            'shifts' => [['selector' => 'body > div.promo-bar', 'label' => 'Free delivery over £50', 'score' => 0.04, 'rect' => ['top' => 64, 'left' => 0, 'width' => $w, 'height' => 40]]],
            'tasks' => array_values(array_filter([['start' => 770, 'ms' => 95], ['start' => 1010, 'ms' => 64], $slow ? ['start' => 1250, 'ms' => 310] : null])),
            'console' => array_values(array_filter([
                ['level' => 'error', 'source' => 'network', 'text' => 'Failed to load resource: the server responded with a status of 404 ()', 'url' => "$base/media/banner-old.webp", 'line' => null],
                $slow ? ['level' => 'error', 'source' => 'exception', 'text' => "TypeError: Cannot read properties of undefined (reading 'width')", 'url' => "$base/static/js/gallery.js", 'line' => 212] : null,
                ['level' => 'warning', 'source' => 'deprecation', 'text' => 'Unload event listeners are deprecated and will be removed.', 'url' => 'https://cdn.consent-vendor.example/cmp.js', 'line' => 1],
            ])),
        ];
    }

    /** A rough wireframe of the page at one stage of loading, as an SVG data URI. */
    private static function frame(int $w, int $h, int $stage, string $title, array $hero): string
    {
        $s = "<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 $w $h'><rect width='$w' height='$h' fill='#fff'/>";
        if ($stage >= 1) {
            $s .= "<rect width='$w' height='64' fill='#1f2937'/><rect x='16' y='22' width='96' height='20' rx='4' fill='#fff'/>";
            $s .= "<rect y='64' width='$w' height='40' fill='#fde68a'/>";
            $y = $hero['top'] + $hero['height'] + 24;
            $s .= "<text x='16' y='$y' font-family='sans-serif' font-size='26' font-weight='700' fill='#111'>".htmlspecialchars($title, ENT_QUOTES)."</text>";
            foreach (range(0, 5) as $i) {
                $s .= "<rect x='16' y='".($y + 24 + $i * 22)."' width='".($w - 32 - ($i % 3) * 40)."' height='10' rx='3' fill='#d1d5db'/>";
            }
        }
        if ($stage === 2) {
            $s .= "<rect x='0' y='{$hero['top']}' width='$w' height='{$hero['height']}' fill='#e5e7eb'/>";
        }
        if ($stage >= 3) {
            $s .= "<rect x='0' y='{$hero['top']}' width='$w' height='{$hero['height']}' fill='#60a5fa'/><circle cx='".($w * 0.7)."' cy='".($hero['top'] + $hero['height'] * 0.4)."' r='".($hero['height'] * 0.18)."' fill='#fbbf24'/>";
            $s .= "<path d='M0 ".($hero['top'] + $hero['height'])." L".($w * 0.35).' '.($hero['top'] + $hero['height'] * 0.45)." L$w ".($hero['top'] + $hero['height'])." Z' fill='#2563eb'/>";
        }
        $s .= '</svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($s);
    }
}
