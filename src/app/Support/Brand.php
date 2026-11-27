<?php

namespace App\Support;

/**
 * The name, icon and accent colour the dashboard, emails and alerts show.
 *
 * By default that's PerfWatch (or APP_NAME from .env). An admin can tick
 * "Use for the dashboard too" in the client report's branding, and then the
 * agency name, the square icon and the accent colour replace it everywhere:
 * a white-labelled install for clients.
 */
class Brand
{
    public const DEFAULT_NAME = 'PerfWatch';

    /** Lucide's "activity" line, the default mark. */
    private const MARK = 'M22 12h-2.48a2 2 0 0 0-1.93 1.46l-2.35 8.36a.25.25 0 0 1-.48 0L9.24 2.18a.25.25 0 0 0-.48 0l-2.35 8.36A2 2 0 0 1 4.49 12H2';

    /** The default accent, close to the stylesheet's oklch(0.55 0.19 262). */
    private const DEFAULT_ACCENT = '#2f6ae0';

    /** The sidebar's hover and current-page backgrounds, which the accent's icon sits on (light, dark). */
    private const LIGHT_BG = '#f4f4f5';

    private const DARK_BG = '#27272a';

    /** Whether the report's branding also brands the dashboard. */
    public static function custom(): bool
    {
        return (bool) (Report::brand()['dashboard'] ?? false);
    }

    public static function name(): string
    {
        if (self::custom() && ($agency = trim((string) Report::brand()['agency'])) !== '') {
            return $agency;
        }
        $app = trim((string) config('app.name'));

        return $app === '' || $app === 'Laravel' ? self::DEFAULT_NAME : $app;
    }

    /** The square icon (a data: URI) for the sidebar, sign-in page and browser tab, or null for the default mark. */
    public static function icon(): ?string
    {
        return self::custom() ? (Report::brand()['icon'] ?? null) : null;
    }

    /** The accent colour, or null for the stylesheet's own. */
    public static function accent(): ?string
    {
        return self::custom() ? (Report::brand()['accent'] ?? null) : null;
    }

    /** What every page gets (Inertia's shared props). */
    public static function shared(): array
    {
        return ['name' => self::name(), 'icon' => self::icon()];
    }

    /**
     * CSS that sets --brand for both themes, or '' when the stylesheet's own colour stands.
     * Each theme's shade is moved towards black or white until it reaches 3:1 against the
     * sidebar it's drawn on (WCAG 1.4.11), so any colour picked stays visible.
     */
    public static function css(): string
    {
        $accent = self::accent();
        if (! $accent || ! preg_match('/^#[0-9a-f]{6}$/i', $accent)) {
            return '';
        }
        $light = self::reach($accent, self::LIGHT_BG, '#000000');
        $dark = self::reach($accent, self::DARK_BG, '#ffffff');

        return 'html:root{--brand:'.$light.';--brand-foreground:'.self::ink($light).'}'
            .'html.dark:root{--brand:'.$dark.';--brand-foreground:'.self::ink($dark).'}';
    }

    /** The browser tab icon: the custom icon, or the default mark in the accent colour. */
    public static function favicon(): string
    {
        if ($icon = self::icon()) {
            return $icon;
        }
        $fill = self::accent() ?: self::DEFAULT_ACCENT;
        $ink = self::ink($fill);
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32"><rect width="32" height="32" rx="7" fill="'.$fill.'"/>'
            .'<g transform="translate(6 6) scale(.8333)"><path d="'.self::MARK.'" fill="none" stroke="'.$ink.'" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/></g></svg>';

        return 'data:image/svg+xml,'.rawurlencode($svg);
    }

    /** Mix $color towards $towards in 5% steps until it reaches $min:1 against $bg. */
    public static function reach(string $color, string $bg, string $towards, float $min = 3.0): string
    {
        $c = self::rgb($color);
        $t = self::rgb($towards);
        for ($i = 0; $i <= 20; $i++) {
            $mix = array_map(fn ($a, $b) => (int) round($a + ($b - $a) * $i / 20), $c, $t);
            if (self::contrast($mix, self::rgb($bg)) >= $min) {
                return self::hex($mix);
            }
        }

        return strtolower($towards);
    }

    /** White or near-black text on $bg, whichever stands out more. */
    public static function ink(string $bg): string
    {
        $c = self::rgb($bg);

        return self::contrast($c, [255, 255, 255]) >= self::contrast($c, [24, 24, 27]) ? '#ffffff' : '#18181b';
    }

    public static function contrast(array $a, array $b): float
    {
        [$x, $y] = [self::luminance($a), self::luminance($b)];

        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }

    private static function luminance(array $rgb): float
    {
        [$r, $g, $b] = array_map(function ($v) {
            $v /= 255;

            return $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        }, $rgb);

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    private static function rgb(string $hex): array
    {
        return array_map('hexdec', str_split(ltrim($hex, '#'), 2));
    }

    private static function hex(array $rgb): string
    {
        return '#'.implode('', array_map(fn ($v) => str_pad(dechex(max(0, min(255, $v))), 2, '0', STR_PAD_LEFT), $rgb));
    }
}
