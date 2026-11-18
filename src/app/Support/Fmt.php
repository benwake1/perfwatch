<?php

namespace App\Support;

/** Formatting helpers for the dashboard views. */
class Fmt
{
    public const LABELS = [
        'lcp' => 'LCP', 'inp' => 'INP', 'cls' => 'CLS', 'fcp' => 'FCP', 'ttfb' => 'TTFB',
        'tbt' => 'TBT',
    ];

    public const NAMES = [
        'lcp' => 'Largest Contentful Paint', 'inp' => 'Interaction to Next Paint', 'cls' => 'Cumulative Layout Shift',
        'fcp' => 'First Contentful Paint', 'ttfb' => 'Time to First Byte',
    ];

    public const ABOUT = [
        'lcp' => 'How long until the main content (usually the hero image or headline) has painted.',
        'inp' => 'How quickly the page responds when someone clicks, taps or types: the slowest interaction of the visit.',
        'cls' => 'How much the layout jumps around while the page is being used.',
        'fcp' => 'How long until anything first appears on screen.',
        'ttfb' => 'How long the server and network take to start sending the page.',
    ];

    /** Percentage change between two numbers, as "+12%" / "-8%"; null when not comparable. */
    public static function change($now, $before): ?float
    {
        if (! is_numeric($now) || ! is_numeric($before) || (float) $before == 0.0) {
            return null;
        }

        return ((float) $now - (float) $before) / (float) $before * 100;
    }

    /**
     * Change in a metric's p75 between two summaries, in percent, or null when
     * either side has too few page views for the comparison to mean anything.
     */
    public static function delta(array $now, array $before, string $m): ?float
    {
        $n = (int) ($now[$m.'_n'] ?? 0);
        $prevN = (int) ($before[$m.'_n'] ?? 0);
        if ($n < 30 || $prevN < 30 || $prevN < 0.1 * $n) {
            return null;
        }

        return self::change($now[$m] ?? null, $before[$m] ?? null);
    }

    /** Good / needs improvement / poor shares (0-100) from a row with {m}_n, {m}_good, {m}_poor. */
    public static function split(array $row, string $m): array
    {
        $n = (int) ($row[$m.'_n'] ?? 0);
        if ($n === 0) {
            return [0, 0, 0, 0];
        }
        $good = 100 * ($row[$m.'_good'] ?? 0) / $n;
        $poor = 100 * ($row[$m.'_poor'] ?? 0) / $n;

        return [$good, max(0, 100 - $good - $poor), $poor, $n];
    }

    public static function value(string $metric, $v): string
    {
        if ($v === null || $v === '' || (is_float($v) && is_nan($v))) {
            return '–';
        }
        $v = (float) $v;

        return match ($metric) {
            'cls' => number_format($v, 2),
            'inp', 'tbt' => number_format($v).' ms',
            default => $v >= 1000 ? number_format($v / 1000, 2).' s' : number_format($v).' ms',
        };
    }

    /** good | ni | poor | none */
    public static function rating(string $metric, $v): string
    {
        if ($v === null || $v === '' || ! config("perf.thresholds.$metric")) {
            return 'none';
        }
        [$good, $poor] = config("perf.thresholds.$metric");

        return $v <= $good ? 'good' : ($v <= $poor ? 'ni' : 'poor');
    }

    public static function pct($part, $whole): string
    {
        return $whole > 0 ? round(100 * $part / $whole).'%' : '–';
    }

    public static function bytes($b): string
    {
        if (! $b) {
            return '–';
        }

        return $b >= 1048576 ? number_format($b / 1048576, 1).' MB' : number_format($b / 1024).' KB';
    }
}
