<?php

namespace App\Support\A11y;

/**
 * The accessibility grade: a pure function of the scan results, the criteria
 * being checked and the weights, so old scans can be regraded. Scored per
 * WCAG success criterion, not per element: a thousand copies of one bug
 * don't outweigh ten different real failures.
 *
 * A grade only says what automated checks found. It is never a statement of
 * conformance, and is always shown with its coverage.
 */
class Grade
{
    /** Bump when the weights or the formula change; every result records it. */
    public const VERSION = '2026-11-30.1';

    public const IMPACT = ['critical' => 10, 'serious' => 6, 'moderate' => 3, 'minor' => 1];

    public const JOURNEY = 1.5;

    private const STATUS_ORDER = ['fail' => 4, 'review' => 3, 'pass' => 2, 'na' => 1];

    /**
     * @param  list<string>  $criteria  the criteria to grade against, e.g. Registry::criteriaFor('2.2', 'AA')
     * @param  array<string, list<string>>  $outcomes  criterion → the rule outcomes seen for it (fail, review, pass, na)
     * @param  array<string, array{impact: string, types: list<string>, elements: int}>  $failures  criterion → its failing elements
     * @param  int  $typesScanned  page types scanned without an error
     * @param  list<string>  $journeyTypes  page types on a key journey (failures there weigh more)
     */
    public static function compute(array $criteria, array $outcomes, array $failures, int $typesScanned, array $journeyTypes = []): array
    {
        $names = Registry::criteria();
        $rows = [];
        $penalty = 0.0;
        $critical = $serious = $criticalOnJourney = false;
        $counts = ['fail' => 0, 'review' => 0, 'pass' => 0, 'na' => 0, 'untested' => 0];

        // A failure of AA contrast is a failure of AAA contrast too, and so on (failedBy in wcag.json).
        foreach ($criteria as $c) {
            foreach ($names[$c]['failedBy'] ?? [] as $lower) {
                if (isset($failures[$lower])) {
                    $failures[$c] = self::merge($failures[$c] ?? null, $failures[$lower]);
                    $outcomes[$c][] = 'fail';
                }
            }
        }

        foreach ($criteria as $c) {
            $seen = $outcomes[$c] ?? [];
            $status = 'untested';
            foreach ($seen as $o) {
                if (isset(self::STATUS_ORDER[$o]) && ($status === 'untested' || self::STATUS_ORDER[$o] > self::STATUS_ORDER[$status])) {
                    $status = $o;
                }
            }
            $f = $failures[$c] ?? null;
            if ($f) {
                $status = 'fail';
            }
            $p = 0.0;
            if ($status === 'fail' && $f) {
                $impact = self::IMPACT[$f['impact']] ?? 1;
                $types = array_values(array_unique($f['types']));
                $breadth = 0.5 + 0.5 * min(1, count($types) / max(1, $typesScanned));
                $journey = array_intersect($types, $journeyTypes) ? self::JOURNEY : 1.0;
                $p = $impact * $breadth * $journey;
                $critical = $critical || $f['impact'] === 'critical';
                $serious = $serious || $f['impact'] === 'serious';
                $criticalOnJourney = $criticalOnJourney || ($f['impact'] === 'critical' && $journey > 1);
            }
            $penalty += $p;
            $counts[$status]++;
            $rows[] = [
                'id' => $c, 'name' => $names[$c]['name'] ?? $c, 'level' => $names[$c]['level'] ?? '',
                'status' => $status, 'impact' => $f['impact'] ?? null, 'elements' => (int) ($f['elements'] ?? 0),
                'types' => count($f['types'] ?? []), 'penalty' => round($p, 2),
            ];
        }

        $score = round(max(0, 100 - $penalty), 1);

        return [
            'score' => $score,
            'grade' => self::letter($score, $critical, $serious, $criticalOnJourney),
            'criteria' => $rows,
            'counts' => $counts,
            'coverage' => ['tested' => count($criteria) - $counts['untested'], 'total' => count($criteria)],
            'version' => self::VERSION,
        ];
    }

    private static function merge(?array $a, array $b): array
    {
        if (! $a) {
            return $b;
        }
        $rank = fn ($i) => self::IMPACT[$i] ?? 0;

        return [
            'impact' => $rank($b['impact']) > $rank($a['impact']) ? $b['impact'] : $a['impact'],
            'types' => array_values(array_unique(array_merge($a['types'], $b['types']))),
            'elements' => $a['elements'] + $b['elements'],
        ];
    }

    public static function letter(float $score, bool $critical, bool $serious, bool $criticalOnJourney = false): string
    {
        return match (true) {
            $criticalOnJourney || $score < 50 => 'F',
            $score >= 90 && ! $critical && ! $serious => 'A',
            $score >= 80 && ! $critical => 'B',
            $score >= 65 => 'C',
            default => 'D',
        };
    }
}
