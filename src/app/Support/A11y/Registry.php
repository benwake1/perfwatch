<?php

namespace App\Support\A11y;

use App\Models\Site;

/**
 * WCAG success criteria and the laws that point at them, read from
 * resources/a11y. Laws resolve to a set of criteria as at a date, so a law
 * whose standard is changing can show today's and the coming set.
 */
class Registry
{
    public const DEFAULT_LAW = 'wcag22aa';

    private static ?array $criteria = null;

    private static ?array $laws = null;

    private static ?array $fixes = null;

    /** @return array<string, array{id: string, name: string, level: string, since: string, removed?: string}> */
    public static function criteria(): array
    {
        if (self::$criteria === null) {
            $rows = json_decode((string) file_get_contents(resource_path('a11y/wcag.json')), true, flags: JSON_THROW_ON_ERROR)['criteria'];
            self::$criteria = collect($rows)->keyBy('id')->all();
        }

        return self::$criteria;
    }

    /** @return array<string, array> */
    public static function laws(): array
    {
        if (self::$laws === null) {
            $rows = json_decode((string) file_get_contents(resource_path('a11y/laws.json')), true, flags: JSON_THROW_ON_ERROR)['laws'];
            self::$laws = collect($rows)->keyBy('id')->all();
        }

        return self::$laws;
    }

    /** Before-and-after examples by rule id (resources/a11y/fixes.json). */
    public static function fixes(): array
    {
        return self::$fixes ??= json_decode((string) file_get_contents(resource_path('a11y/fixes.json')), true, flags: JSON_THROW_ON_ERROR)['rules'];
    }

    public static function law(string $id): ?array
    {
        return self::laws()[$id] ?? null;
    }

    public const VERSIONS = ['2.0', '2.1', '2.2'];

    public const LEVELS = ['A', 'AA', 'AAA'];

    public const DEFAULT_TARGET = '2.2-AA';

    /** The criteria of a WCAG version at a level and the levels below it. In order: 1.1.1, 1.2.1, … 1.4.10. */
    public static function criteriaFor(string $wcag, string $level): array
    {
        $levels = array_slice(self::LEVELS, 0, array_search($level, self::LEVELS, true) + 1);
        $ids = [];
        foreach (self::criteria() as $id => $c) {
            $added = version_compare($c['since'], $wcag, '<=');
            $gone = isset($c['removed']) && version_compare($c['removed'], $wcag, '<=');
            if ($added && ! $gone && in_array($c['level'], $levels, true)) {
                $ids[] = $id;
            }
        }
        usort($ids, 'version_compare');

        return $ids;
    }

    /** The obligation that applies on a date (Y-m-d): the latest one already in force. */
    public static function current(array $law, ?string $date = null): ?array
    {
        $date ??= now()->toDateString();
        $now = array_filter($law['obligations'] ?? [], fn ($o) => $o['from'] !== null && $o['from'] <= $date && (($o['to'] ?? null) === null || $o['to'] > $date));
        usort($now, fn ($a, $b) => strcmp($b['from'], $a['from']));

        return $now[0] ?? null;
    }

    /** Obligations that don't apply yet: a later start date, or one still to be set. */
    public static function upcoming(array $law, ?string $date = null): array
    {
        $date ??= now()->toDateString();

        return array_values(array_filter($law['obligations'] ?? [], fn ($o) => $o['from'] === null || $o['from'] > $date));
    }

    /** Every WCAG version and level, e.g. "2.2-AA" => ['wcag' => '2.2', 'level' => 'AA', 'label' => 'WCAG 2.2 AA']. */
    public static function targets(): array
    {
        $out = [];
        foreach (self::VERSIONS as $v) {
            foreach (self::LEVELS as $l) {
                $out["$v-$l"] = ['wcag' => $v, 'level' => $l, 'label' => "WCAG $v $l"];
            }
        }

        return $out;
    }

    /** The WCAG version and level a site's developers are working to: its headline grade. */
    public static function siteTarget(Site $site): string
    {
        return array_key_exists((string) $site->a11y_target, self::targets()) ? (string) $site->a11y_target : self::DEFAULT_TARGET;
    }

    /** The laws a site is checked against; plain WCAG 2.2 AA when none are ticked. */
    public static function siteLaws(Site $site): array
    {
        $ids = array_values(array_filter($site->a11y_laws ?? [], fn ($id) => self::law($id) !== null));

        return $ids ?: [self::DEFAULT_LAW];
    }

    /** The criteria each law checks today, and the laws that include a criterion. */
    public static function lawsByCriterion(array $lawIds, ?string $date = null): array
    {
        $out = [];
        foreach ($lawIds as $id) {
            $law = self::law($id);
            $o = $law ? self::current($law, $date) : null;
            foreach ($o ? self::criteriaFor($o['wcag'], $o['level']) : [] as $c) {
                $out[$c][] = $law['short'];
            }
        }

        return $out;
    }
}
