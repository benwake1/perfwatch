<?php

namespace App\Support;

/**
 * Small, print-ready SVG charts for the PDF report. Drawn on the server so the
 * report needs no JavaScript: what Chrome prints is exactly what's in the HTML.
 */
class ReportCharts
{
    public const GOOD = '#0c8a4f';

    public const NI = '#c27c0e';

    public const POOR = '#c8382c';

    public const INK = '#1d1d1f';

    public const MUTED = '#86868b';

    public const GRID = '#e8e8ed';

    private static int $ids = 0;

    private static function id(): string
    {
        return 'rc'.(++self::$ids);
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_XML1);
    }

    /**
     * A daily p75 line over the month, on faint good / needs-improvement / poor
     * bands, with release markers. $rows are trend rows [t, {metric}, views].
     */
    public static function trend(string $metric, array $rows, array $markers, string $accent, int $w = 520, int $h = 150): string
    {
        [$good, $poor] = config("perf.thresholds.$metric");
        $vals = array_map(fn ($r) => isset($r[$metric]) && $r[$metric] !== null ? (float) $r[$metric] : null, $rows);
        $present = array_filter($vals, fn ($v) => $v !== null);
        if (count($present) < 2) {
            return '<div class="nochart">Not enough data for a trend</div>';
        }
        $pl = 44;
        $pr = 8;
        $pt = 8;
        $pb = 20;
        $iw = $w - $pl - $pr;
        $ih = $h - $pt - $pb;
        $max = max(max($present) * 1.12, $good * 1.15);
        $max = self::nice($max);
        $n = count($rows);
        $x = fn ($i) => $pl + ($n <= 1 ? 0 : $i * $iw / ($n - 1));
        $y = fn ($v) => $pt + $ih - min($v, $max) / $max * $ih;

        $svg = "<svg viewBox=\"0 0 $w $h\" width=\"100%\" xmlns=\"http://www.w3.org/2000/svg\" class=\"chart\">";
        // Rating bands.
        $bands = [[0, $good, self::GOOD], [$good, $poor, self::NI], [$poor, $max, self::POOR]];
        foreach ($bands as [$a, $b, $c]) {
            if ($a >= $max) {
                continue;
            }
            $y1 = $y(min($b, $max));
            $y2 = $y($a);
            $svg .= sprintf('<rect x="%d" y="%.1f" width="%d" height="%.1f" fill="%s" fill-opacity="0.06"/>', $pl, $y1, $iw, $y2 - $y1, $c);
        }
        // Grid and axis labels.
        foreach ([0, 0.5, 1] as $f) {
            $v = $max * $f;
            $yy = $y($v);
            $svg .= sprintf('<line x1="%d" x2="%d" y1="%.1f" y2="%.1f" stroke="%s" stroke-width="1"/>', $pl, $pl + $iw, $yy, $yy, self::GRID);
            $svg .= sprintf('<text x="%d" y="%.1f" text-anchor="end" font-size="9" fill="%s">%s</text>', $pl - 6, $yy + 3, self::MUTED, self::e(self::axis($metric, $v)));
        }
        // The "good" threshold.
        $svg .= sprintf('<line x1="%d" x2="%d" y1="%.1f" y2="%.1f" stroke="%s" stroke-width="1" stroke-dasharray="3 3"/>', $pl, $pl + $iw, $y($good), $y($good), self::GOOD);
        // Release markers.
        $index = array_flip(array_map(fn ($r) => substr((string) $r['t'], 0, 10), $rows));
        foreach ($markers as $mk) {
            if (! isset($index[$mk['t']])) {
                continue;
            }
            $xx = $x($index[$mk['t']]);
            $svg .= sprintf('<line x1="%.1f" x2="%.1f" y1="%d" y2="%d" stroke="%s" stroke-width="1" stroke-opacity="0.5"/>', $xx, $xx, $pt, $pt + $ih, self::INK);
            $svg .= sprintf('<path d="M%.1f %d l3 -5 h-6z" fill="%s"/>', $xx, $pt + 5, self::INK);
        }
        // Area and line, broken where a day has no data.
        $segments = [];
        $cur = [];
        foreach ($vals as $i => $v) {
            if ($v === null) {
                if ($cur) {
                    $segments[] = $cur;
                }
                $cur = [];

                continue;
            }
            $cur[] = [$x($i), $y($v)];
        }
        if ($cur) {
            $segments[] = $cur;
        }
        foreach ($segments as $seg) {
            $line = implode(' ', array_map(fn ($p) => sprintf('%.1f,%.1f', $p[0], $p[1]), $seg));
            if (count($seg) > 1) {
                $area = sprintf('M%.1f,%.1f L', $seg[0][0], $pt + $ih).$line.sprintf(' L%.1f,%.1f Z', end($seg)[0], $pt + $ih);
                $svg .= '<path d="'.$area.'" fill="'.$accent.'" fill-opacity="0.10"/>';
            }
            $svg .= '<polyline points="'.$line.'" fill="none" stroke="'.$accent.'" stroke-width="2" stroke-linejoin="round" stroke-linecap="round"/>';
        }
        $last = end($segments);
        $lp = end($last);
        $svg .= sprintf('<circle cx="%.1f" cy="%.1f" r="3.5" fill="%s" stroke="#fff" stroke-width="1.5"/>', $lp[0], $lp[1], $accent);
        // X labels: first, middle, last day.
        foreach ([0, intdiv($n - 1, 2), $n - 1] as $j => $i) {
            $anchor = ['start', 'middle', 'end'][$j];
            $label = date('j M', strtotime(substr((string) $rows[$i]['t'], 0, 10)));
            $svg .= sprintf('<text x="%.1f" y="%d" text-anchor="%s" font-size="9" fill="%s">%s</text>', $x($i), $h - 5, $anchor, self::MUTED, $label);
        }

        return $svg.'</svg>';
    }

    /** A rounded good / needs improvement / poor share bar. */
    public static function split(float $good, float $ni, float $poor, int $w = 200, int $h = 8): string
    {
        $total = max(0.001, $good + $ni + $poor);
        $svg = "<svg viewBox=\"0 0 $w $h\" width=\"100%\" height=\"$h\" preserveAspectRatio=\"none\" xmlns=\"http://www.w3.org/2000/svg\">";
        $id = self::id();
        $svg .= "<clipPath id=\"$id\"><rect width=\"$w\" height=\"$h\" rx=\"".($h / 2)."\"/></clipPath><g clip-path=\"url(#$id)\">";
        $x = 0;
        foreach ([[$good, self::GOOD], [$ni, self::NI], [$poor, self::POOR]] as [$v, $c]) {
            $ww = $v / $total * $w;
            if ($ww > 0) {
                $svg .= sprintf('<rect x="%.2f" width="%.2f" height="%d" fill="%s"/>', $x, max(0, $ww - ($x + $ww < $w - 0.5 ? 1.5 : 0)), $h, $c);
            }
            $x += $ww;
        }

        return $svg.'</g></svg>';
    }

    /** A Lighthouse-style score ring. */
    public static function ring(?float $score, int $size = 64): string
    {
        $r = $size / 2 - 5;
        $c = 2 * M_PI * $r;
        $s = $score === null ? 0 : max(0, min(100, $score));
        $col = $score === null ? self::MUTED : ($s >= 90 ? self::GOOD : ($s >= 50 ? self::NI : self::POOR));
        $half = $size / 2;

        return "<svg viewBox=\"0 0 $size $size\" width=\"$size\" height=\"$size\" xmlns=\"http://www.w3.org/2000/svg\">"
            ."<circle cx=\"$half\" cy=\"$half\" r=\"$r\" fill=\"$col\" fill-opacity=\"0.08\" stroke=\"$col\" stroke-opacity=\"0.18\" stroke-width=\"5\"/>"
            .sprintf('<circle cx="%s" cy="%s" r="%s" fill="none" stroke="%s" stroke-width="5" stroke-linecap="round" stroke-dasharray="%.2f %.2f" transform="rotate(-90 %s %s)"/>',
                $half, $half, $r, $col, $c * $s / 100, $c, $half, $half)
            .sprintf('<text x="%s" y="%s" text-anchor="middle" font-size="%d" font-weight="700" fill="%s">%s</text>', $half, $half + $size * 0.11, (int) ($size * 0.32), $col, $score === null ? '–' : round($s))
            .'</svg>';
    }

    /** A sparkline of lab scores over the month. */
    public static function spark(array $values, int $w = 120, int $h = 28): string
    {
        $pts = array_values(array_filter($values, fn ($v) => $v !== null));
        if (count($pts) < 2) {
            return '';
        }
        $n = count($pts);
        $min = min(min($pts), 40);
        $line = [];
        foreach ($pts as $i => $v) {
            $line[] = sprintf('%.1f,%.1f', 2 + $i * ($w - 4) / ($n - 1), 2 + ($h - 4) * (1 - ($v - $min) / max(1, 100 - $min)));
        }
        $lastV = end($pts);
        $col = $lastV >= 90 ? self::GOOD : ($lastV >= 50 ? self::NI : self::POOR);
        [$lx, $ly] = explode(',', end($line));

        return "<svg viewBox=\"0 0 $w $h\" width=\"$w\" height=\"$h\" xmlns=\"http://www.w3.org/2000/svg\"><polyline points=\"".implode(' ', $line)."\" fill=\"none\" stroke=\"$col\" stroke-width=\"1.5\" stroke-linejoin=\"round\"/><circle cx=\"$lx\" cy=\"$ly\" r=\"2.5\" fill=\"$col\"/></svg>";
    }

    /** Stacked bar of page weight by file type. */
    public static function weight(?array $types, int $w = 220, int $h = 10): string
    {
        if (! $types) {
            return '';
        }
        $colors = self::WEIGHT_COLOURS;
        $total = max(1, array_sum($types));
        $id = self::id();
        $svg = "<svg viewBox=\"0 0 $w $h\" width=\"100%\" height=\"$h\" preserveAspectRatio=\"none\" xmlns=\"http://www.w3.org/2000/svg\"><clipPath id=\"$id\"><rect width=\"$w\" height=\"$h\" rx=\"3\"/></clipPath><g clip-path=\"url(#$id)\">";
        $x = 0;
        foreach ($colors as $k => $c) {
            $ww = ($types[$k] ?? 0) / $total * $w;
            if ($ww > 0.5) {
                $svg .= sprintf('<rect x="%.2f" width="%.2f" height="%d" fill="%s"/>', $x, max(0, $ww - 1), $h, $c);
            }
            $x += $ww;
        }

        return $svg.'</g></svg>';
    }

    public const WEIGHT_COLOURS = ['js' => '#f5b70a', 'img' => '#3b82f6', 'css' => '#8b5cf6', 'font' => '#ec4899', 'html' => '#14b8a6', 'media' => '#64748b', 'other' => '#cbd5e1'];

    private static function nice(float $v): float
    {
        if ($v <= 0) {
            return 1;
        }
        $p = 10 ** floor(log10($v));
        foreach ([1, 1.5, 2, 2.5, 3, 4, 5, 6, 8, 10] as $s) {
            if ($s * $p >= $v) {
                return $s * $p;
            }
        }

        return 10 * $p;
    }

    private static function axis(string $m, float $v): string
    {
        if ($m === 'cls') {
            return number_format($v, 2);
        }
        if ($m === 'inp') {
            return number_format($v).'ms';
        }

        return $v >= 1000 ? rtrim(rtrim(number_format($v / 1000, 1), '0'), '.').'s' : number_format($v).'ms';
    }
}
