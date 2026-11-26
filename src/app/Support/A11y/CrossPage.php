<?php

namespace App\Support\A11y;

use App\Models\LabTask;
use App\Support\ClickHouse;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Checks made across the pages of a scan, from the summary each desktop page
 * scan saves in a11y_scans.signals: navigation in the same order (3.2.3),
 * the same things named the same way (3.2.4), help in the same place
 * (3.2.6), more than one way to find pages (2.4.5) and where you are
 * (2.4.8). Once a scan has finished, what they find is saved as elements in
 * a11y_instances like any other rule, so it shows in the issues list, and
 * their outcomes go into the grade.
 */
class CrossPage
{
    public const HELP_URL = 'https://www.w3.org/WAI/WCAG22/Understanding/';

    /** Rule id => criteria, impact, help, Understanding page. */
    public const RULES = [
        'pw-consistent-nav' => ['criteria' => ['3.2.3'], 'impact' => 'moderate', 'url' => 'consistent-navigation',
            'help' => 'Navigation repeated on several pages must keep its links in the same order (PerfWatch check across the pages scanned)'],
        'pw-consistent-names' => ['criteria' => ['3.2.4'], 'impact' => 'moderate', 'url' => 'consistent-identification',
            'help' => 'Links and buttons that do the same thing should have the same name on every page (PerfWatch check across the pages scanned)'],
        'pw-consistent-help' => ['criteria' => ['3.2.6'], 'impact' => 'moderate', 'url' => 'consistent-help',
            'help' => 'Help, contact details and chat should be in the same place on every page (PerfWatch check across the pages scanned)'],
        'pw-multiple-ways' => ['criteria' => ['2.4.5'], 'impact' => 'moderate', 'url' => 'multiple-ways',
            'help' => 'There should be more than one way to find a page, such as navigation and search, or a site map (PerfWatch check)'],
        'pw-location' => ['criteria' => ['2.4.8'], 'impact' => 'minor', 'url' => 'location',
            'help' => 'Pages should show where you are in the site, such as breadcrumbs or the current page marked in the navigation (PerfWatch check)'],
    ];

    /** Most elements one rule saves, so a big site can't fill the table. */
    public const MAX_PER_RULE = 50;

    /**
     * Each criterion's outcome from the cross-page checks. Saved with the
     * task once it has finished, along with its elements; computed again,
     * without saving, while it's still running.
     *
     * @return array<string, string> criterion => outcome
     */
    public static function outcomes(LabTask $task, ClickHouse $ch): array
    {
        if ($task->kind !== 'a11y') {
            return [];
        }
        if (isset($task->result['cross'])) {
            return $task->result['cross'];
        }
        try {
            $found = self::evaluate(self::pages($task, $ch));
        } catch (Throwable $e) {
            report($e);

            return [];
        }
        if ($task->status === 'running') {
            return $found['outcomes'];
        }
        // Once, even with two requests at the same moment: the elements go in a single time.
        Cache::lock("a11y-cross:{$task->id}", 60)->get(function () use ($task, $ch, $found) {
            $fresh = $task->fresh();
            if (isset($fresh->result['cross'])) {
                return;
            }
            if ($found['instances']) {
                $ch->insert('a11y_instances', self::rows($task, $found['instances']));
            }
            $fresh->forceFill(['result' => [...($fresh->result ?? []), 'cross' => $found['outcomes']]])->save();
            $task->setRawAttributes($fresh->getAttributes(), true);
        });

        return $found['outcomes'];
    }

    /** The desktop page summaries of a scan. */
    public static function pages(LabTask $task, ClickHouse $ch): array
    {
        $out = [];
        foreach ($ch->select("SELECT url, path, page_type, signals FROM a11y_scans
            WHERE site_id = {site:UInt32} AND task_id = {task:String} AND device = 'desktop' AND error = '' AND signals != ''
            ORDER BY url LIMIT 1 BY url", ['site' => $task->site_id, 'task' => $task->id]) as $r) {
            $s = json_decode((string) $r['signals'], true);
            if (is_array($s['page'] ?? null)) {
                $out[] = ['url' => $r['url'], 'path' => $r['path'] ?: '/', 'page_type' => $r['page_type'], 'page' => $s['page']];
            }
        }

        return $out;
    }

    /**
     * The checks on a list of pages ({url, path, page_type, page: summary}).
     * Outcomes are by criterion; instances are {rule, kind, page, selector, html, summary}.
     *
     * @return array{outcomes: array<string, string>, instances: list<array>}
     */
    public static function evaluate(array $pages): array
    {
        $outcomes = [];
        $instances = [];
        foreach (['nav', 'names', 'help', 'ways', 'location'] as $check) {
            [$rule, $outcome, $found] = [self::class, $check]($pages);
            if ($outcome !== null) {
                foreach (self::RULES[$rule]['criteria'] as $c) {
                    $outcomes[$c] = $outcome;
                }
            }
            foreach (array_slice($found, 0, self::MAX_PER_RULE) as $f) {
                $instances[] = ['rule' => $rule] + $f;
            }
        }

        return ['outcomes' => $outcomes, 'instances' => $instances];
    }

    /** 3.2.3: links that appear in the navigation of two pages come in the same order. */
    private static function nav(array $pages): array
    {
        $withNav = array_values(array_filter($pages, fn ($p) => count($p['page']['nav'] ?? []) >= 2));
        if (count($withNav) < 2) {
            return ['pw-consistent-nav', null, []];
        }
        // Compare with the most common navigation.
        $counts = [];
        foreach ($withNav as $i => $p) {
            $sig = json_encode(array_column($p['page']['nav'], 0));
            $counts[$sig] ??= ['n' => 0, 'i' => $i];
            $counts[$sig]['n']++;
        }
        uasort($counts, fn ($a, $b) => $b['n'] <=> $a['n'] ?: $a['i'] <=> $b['i']);
        $ref = $withNav[reset($counts)['i']];
        $refKeys = array_column($ref['page']['nav'], 0);
        $refNames = array_column($ref['page']['nav'], 1, 0);
        $compared = false;
        $found = [];
        foreach ($withNav as $p) {
            if ($p['url'] === $ref['url']) {
                continue;
            }
            $keys = array_column($p['page']['nav'], 0);
            $common = array_values(array_intersect($keys, $refKeys));
            if (count($common) < 2) {
                continue;
            }
            $compared = true;
            $inRef = array_values(array_intersect($refKeys, $keys));
            foreach ($common as $i => $k) {
                if ($inRef[$i] !== $k) {
                    $names = array_column($p['page']['nav'], 1, 0);
                    $found[] = ['page' => $p, 'kind' => 'fail', 'selector' => $p['page']['navSel'] ?: 'nav', 'html' => $p['page']['navHtml'] ?? '',
                        'summary' => sprintf('Here “%s” comes before “%s” in the navigation, but on %s it’s the other way round. Keep links that repeat on several pages in the same order; adding links is fine.',
                            self::label($names[$k] ?? '', $k), self::label($refNames[$inRef[$i]] ?? '', $inRef[$i]), $ref['path'])];
                    break;
                }
            }
        }

        return ['pw-consistent-nav', $found ? 'fail' : ($compared ? 'pass' : null), $found];
    }

    /** 3.2.4: the same destination (or icon) called different things on different pages. A hint: some differences are right. */
    private static function names(array $pages): array
    {
        if (count($pages) < 2) {
            return ['pw-consistent-names', null, []];
        }
        $norm = fn (string $n) => trim(preg_replace('/\s+/', ' ', preg_replace('/[\d\p{P}\p{S}]+/u', ' ', mb_strtolower($n))));
        // key => page index => [normalised name => entry]
        $by = [];
        foreach ($pages as $i => $p) {
            foreach ($p['page']['names'] ?? [] as $e) {
                $n = $norm((string) ($e['n'] ?? ''));
                if ($n !== '') {
                    $by[$e['k']][$i][$n] ??= $e;
                }
            }
        }
        $found = [];
        foreach ($by as $key => $perPage) {
            if (count($perPage) < 2) {
                continue;
            }
            $idx = array_keys($perPage);
            $flagged = [];
            foreach ($idx as $a) {
                foreach ($idx as $b) {
                    if ($a >= $b) {
                        continue;
                    }
                    $na = array_keys($perPage[$a]);
                    $nb = array_keys($perPage[$b]);
                    // One page's names inside the other's is fine (a page with an extra link); different names on both sides isn't.
                    if (! array_diff($na, $nb) || ! array_diff($nb, $na)) {
                        continue;
                    }
                    foreach ([[$a, $b, $na, $nb], [$b, $a, $nb, $na]] as [$here, $there, $mine, $theirs]) {
                        foreach (array_diff($mine, $theirs) as $n) {
                            if (isset($flagged["$here|$n"])) {
                                continue;
                            }
                            $flagged["$here|$n"] = true;
                            $e = $perPage[$here][$n];
                            $other = $perPage[$there][array_values(array_diff($theirs, $mine))[0]];
                            $what = str_starts_with($key, 'icon:') ? 'This icon' : 'This link to '.$key;
                            $found[] = ['page' => $pages[$here], 'kind' => 'review', 'selector' => $e['s'] ?? 'a', 'html' => $e['h'] ?? '',
                                'summary' => sprintf('%s is called “%s” here and “%s” on %s. Check the same thing has the same name everywhere.', $what, $e['n'], $other['n'], $pages[$there]['path'])];
                        }
                    }
                }
            }
        }

        return ['pw-consistent-names', $found ? 'review' : 'looked', $found];
    }

    /** 3.2.6: help and contact links, phone numbers and chat in the same part of the page, in the same order. */
    private static function help(array $pages): array
    {
        $with = array_values(array_filter($pages, fn ($p) => ! empty($p['page']['help'])));
        if (! $with) {
            // No help offered on any page: the criterion doesn't apply. On one page there's nothing to compare yet.
            return ['pw-consistent-help', count($pages) >= 2 ? 'na' : null, []];
        }
        if (count($with) < 2) {
            return ['pw-consistent-help', 'looked', []];
        }
        // Where each help item is on most pages.
        $regions = [];
        foreach ($with as $p) {
            foreach ($p['page']['help'] as $h) {
                $regions[$h['k']][$h['r']] = ($regions[$h['k']][$h['r']] ?? 0) + 1;
            }
        }
        $usual = array_map(function ($r) {
            arsort($r);

            return array_key_first($r);
        }, $regions);
        usort($with, fn ($a, $b) => count($b['page']['help']) <=> count($a['page']['help']));
        $ref = $with[0];
        $refKeys = array_column($ref['page']['help'], 'k');
        $found = [];
        $compared = false;
        foreach ($with as $p) {
            foreach ($p['page']['help'] as $h) {
                if (array_sum($regions[$h['k']]) >= 2 && $h['r'] !== $usual[$h['k']]) {
                    $compared = true;
                    $found[] = ['page' => $p, 'kind' => 'fail', 'selector' => $h['s'] ?? 'a', 'html' => $h['h'] ?? '',
                        'summary' => sprintf('“%s” is in the %s here, but in the %s on most pages. Keep help in the same place on every page.', self::label($h['n'] ?? '', $h['k']), self::region($h['r']), self::region($usual[$h['k']]))];
                }
            }
            if ($p['url'] === $ref['url']) {
                continue;
            }
            $keys = array_column($p['page']['help'], 'k');
            $common = array_values(array_intersect($keys, $refKeys));
            if (count($common) >= 1) {
                $compared = true;
            }
            $inRef = array_values(array_intersect($refKeys, $keys));
            foreach ($common as $i => $k) {
                if ($inRef[$i] !== $k) {
                    $h = collect($p['page']['help'])->firstWhere('k', $k);
                    $found[] = ['page' => $p, 'kind' => 'fail', 'selector' => $h['s'] ?? 'a', 'html' => $h['h'] ?? '',
                        'summary' => sprintf('Help comes in a different order here from %s (“%s” first). Keep help in the same order on every page.', $ref['path'], self::label($h['n'] ?? '', $k))];
                    break;
                }
            }
        }

        return ['pw-consistent-help', $found ? 'fail' : ($compared ? 'pass' : 'looked'), $found];
    }

    /** 2.4.5: navigation plus search or a site map on every page passes; a page with neither is to check. */
    private static function ways(array $pages): array
    {
        if (! $pages) {
            return ['pw-multiple-ways', null, []];
        }
        $found = [];
        $nav = false;
        foreach ($pages as $p) {
            $nav = $nav || ! empty($p['page']['nav']);
            if (empty($p['page']['search']) && empty($p['page']['sitemap'])) {
                $found[] = ['page' => $p, 'kind' => 'review', 'selector' => 'body', 'html' => '<body>',
                    'summary' => 'No search and no link to a site map found on this page. Check there’s another way to find pages besides the navigation, such as a list of every page, unless this page is a step in a process.'];
            }
        }
        if (! $found && ! $nav) {
            $found[] = ['page' => $pages[0], 'kind' => 'review', 'selector' => 'body', 'html' => '<body>',
                'summary' => 'Search found, but no navigation in a header or nav landmark. Check there’s a second way to find pages.'];
        }

        return ['pw-multiple-ways', $found ? 'review' : 'pass', $found];
    }

    /** 2.4.8 (AAA): breadcrumbs or the current page marked in the navigation, on every page but the home page. */
    private static function location(array $pages): array
    {
        $inner = array_values(array_filter($pages, fn ($p) => $p['path'] !== '/'));
        if (! $inner) {
            return ['pw-location', $pages ? 'looked' : null, []];
        }
        $found = [];
        foreach ($inner as $p) {
            if (empty($p['page']['breadcrumb']) && empty($p['page']['current'])) {
                $found[] = ['page' => $p, 'kind' => 'review', 'selector' => $p['page']['navSel'] ?: 'body', 'html' => $p['page']['navHtml'] ?? '<body>',
                    'summary' => 'No breadcrumbs, and nothing in the navigation is marked as the current page (aria-current). Check people can tell where they are in the site.'];
            }
        }

        return ['pw-location', $found ? 'review' : 'pass', $found];
    }

    private static function label(string $name, string $key): string
    {
        return $name !== '' ? mb_substr($name, 0, 60) : $key;
    }

    private static function region(string $r): string
    {
        return ['header' => 'header', 'footer' => 'footer', 'nav' => 'navigation', 'aside' => 'sidebar', 'main' => 'main content'][$r] ?? 'page';
    }

    /** ClickHouse a11y_instances rows, with ids like the worker's: the same finding on many pages is one issue. */
    public static function rows(LabTask $task, array $instances): array
    {
        $now = now()->format('Y-m-d H:i:s');

        return array_map(function ($f) use ($task, $now) {
            $r = self::RULES[$f['rule']];
            $sel = mb_substr((string) $f['selector'], 0, 1000);

            return [
                'site_id' => $task->site_id, 'task_id' => $task->id, 'run_at' => $now, 'url' => $f['page']['url'], 'path' => $f['page']['path'],
                'page_type' => (string) $f['page']['page_type'], 'device' => 'desktop',
                'fingerprint' => substr(sha1("{$f['rule']}|{$f['page']['page_type']}|$sel|"), 0, 20),
                'component' => substr(sha1("{$f['rule']}|*|$sel|"), 0, 20),
                'state' => 'across pages', 'rule' => $f['rule'], 'kind' => $f['kind'], 'impact' => $r['impact'], 'criteria' => $r['criteria'],
                'selector' => $sel, 'html' => mb_substr((string) $f['html'], 0, 600), 'summary' => mb_substr((string) $f['summary'], 0, 800),
                'help' => $r['help'], 'help_url' => self::HELP_URL.$r['url'],
            ];
        }, $instances);
    }
}
