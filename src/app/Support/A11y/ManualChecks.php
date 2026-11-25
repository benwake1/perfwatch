<?php

namespace App\Support\A11y;

use App\Models\A11yManualCheck;
use App\Models\Deploy;
use App\Models\LabTask;
use App\Models\Site;
use App\Support\ClickHouse;

/**
 * Results people record for success criteria automated checks can't decide
 * (are the captions right, does the link text make sense, does the focus
 * order follow the page). A result counts for the scan it was recorded
 * against and later ones, for a year: pages change, so it has to be checked
 * again, and a release, a new page type or new elements on the criterion
 * since it was recorded mark it as maybe out of date. Automation wins: a
 * criterion the scan finds failing stays failing whatever was recorded by
 * hand. Features a site says it doesn't have (video, time limits…) mark
 * their criteria as not on these pages, unless a person recorded otherwise.
 */
class ManualChecks
{
    public const RESULTS = ['pass' => 'Passes', 'fail' => 'Fails', 'na' => 'Not on these pages'];

    /** Months a result by hand counts for. */
    public const MONTHS = 12;

    /** Days before expiry that a result is flagged as expiring, and people are told. */
    public const WARN_DAYS = 30;

    /** Screenshots per result, and the size of each. */
    public const MAX_EVIDENCE = 3;

    public const MAX_EVIDENCE_KB = 3072;

    /** The rule id a failure found by hand has in the issues list. */
    public const RULE = 'by-hand';

    private static ?array $guide = null;

    /** How to check each criterion, and the features a site may not have (resources/a11y/checks.json). */
    public static function guide(): array
    {
        return self::$guide ??= json_decode((string) file_get_contents(resource_path('a11y/checks.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<string, array{label: string, hint: string, criteria: list<string>}> */
    public static function features(): array
    {
        return self::guide()['features'];
    }

    /** Criterion → the feature the site said it doesn't have that covers it. */
    public static function absent(Site $site): array
    {
        $out = [];
        foreach (array_intersect_key(self::features(), array_flip($site->a11y_absent ?? [])) as $key => $f) {
            foreach ($f['criteria'] as $c) {
                $out[$c] ??= $key;
            }
        }

        return $out;
    }

    /** The issue id of a failure found by hand: stable, so its status and assignee carry over. */
    public static function issueKey(string $criterion): string
    {
        return substr(hash('sha256', 'by-hand|'.$criterion), 0, 32);
    }

    /**
     * Every result recorded for a site, by criterion, and whether it counts
     * for this scan; with a ClickHouse client, also what changed since
     * (releases, page types, elements on the criterion).
     *
     * @return array<string, array>
     */
    public static function forSite(int $siteId, ?LabTask $task = null, ?ClickHouse $ch = null): array
    {
        $checks = A11yManualCheck::where('site_id', $siteId)->with(['user:id,name', 'evidence:id,manual_check_id,name,bytes,mime'])->get();
        $since = $task && $ch ? self::changedSince($checks->all(), $task, $ch) : [];
        $pastWarn = now()->addDays(self::WARN_DAYS);

        return $checks->mapWithKeys(fn ($m) => [$m->criterion => [
            'result' => $m->result, 'impact' => $m->impact, 'note' => $m->note, 'by' => $m->user?->name,
            'pages' => $m->pages ?? [], 'tools' => $m->tools,
            'evidence' => $m->evidence->map(fn ($e) => ['id' => $e->id, 'name' => $e->name, 'kb' => (int) ceil($e->bytes / 1024)])->values()->all(),
            'at' => $m->updated_at->format('j M Y'), 'expires' => self::expiry($m)->format('j M Y'),
            'applies' => $task ? self::applies($m, $task) : false,
            'expired' => self::expiry($m)->isPast(),
            'expiring' => ! self::expiry($m)->isPast() && self::expiry($m)->lte($pastWarn),
            'stale' => $since[$m->criterion] ?? [],
            'source' => 'person',
        ]])->all();
    }

    /**
     * The results that count for a scan, for grading: criterion → result and
     * impact. Features the site doesn't have count as not on these pages
     * where nobody recorded a result. A failure by hand whose issue was
     * marked not a real problem is left out, as a scanned one would be.
     */
    public static function forTask(LabTask $task, array $skip = []): array
    {
        $out = array_map(fn ($m) => ['result' => $m['result'], 'impact' => $m['impact']],
            array_filter(self::forSite($task->site_id, $task), fn ($m) => $m['applies']));
        foreach ($out as $c => $m) {
            if ($m['result'] === 'fail' && in_array(self::issueKey($c), $skip, true)) {
                unset($out[$c]);
            }
        }
        $site = $task->site ?? Site::find($task->site_id);
        foreach ($site ? self::absent($site) : [] as $c => $feature) {
            $out[$c] ??= ['result' => 'na', 'impact' => null];
        }

        return $out;
    }

    public static function expiry(A11yManualCheck $m)
    {
        return $m->updated_at->copy()->addMonths(self::MONTHS);
    }

    public static function applies(A11yManualCheck $m, LabTask $task): bool
    {
        return $task->created_at->gte($m->applies_from) && $task->created_at->lte(self::expiry($m));
    }

    /**
     * What changed between the scan each result was recorded against and
     * this one: releases, new page types, and elements on the criterion the
     * earlier scan didn't have. Any of these means the result may be out of date.
     *
     * @param  list<A11yManualCheck>  $checks
     * @return array<string, list<string>> criterion → reasons
     */
    public static function changedSince(array $checks, LabTask $task, ClickHouse $ch): array
    {
        $checks = array_values(array_filter($checks, fn ($m) => self::applies($m, $task)));
        if (! $checks) {
            return [];
        }
        $out = [];
        $releases = Deploy::where('site_id', $task->site_id)->where('kind', 'release')
            ->where('deployed_at', '<=', $task->created_at)->where('deployed_at', '>=', min(array_map(fn ($m) => $m->updated_at, $checks)))
            ->pluck('deployed_at');
        $from = array_values(array_unique(array_filter(array_map(fn ($m) => $m->task_id !== $task->id ? $m->task_id : null, $checks))));
        $types = $keys = [];
        if ($from) {
            $ids = [...$from, $task->id];
            foreach ($ch->select("SELECT task_id, groupUniqArray(page_type) AS types FROM a11y_scans
                WHERE site_id = {site:UInt32} AND task_id IN {ids:Array(String)} AND error = '' GROUP BY task_id",
                ['site' => $task->site_id, 'ids' => $ids]) as $r) {
                $types[$r['task_id']] = $r['types'];
            }
            $key = Scans::KEY;
            foreach ($ch->select("SELECT task_id, c, groupUniqArray($key) AS issue_keys FROM a11y_instances ARRAY JOIN criteria AS c
                WHERE site_id = {site:UInt32} AND task_id IN {ids:Array(String)} AND has({cs:Array(String)}, c) GROUP BY task_id, c",
                ['site' => $task->site_id, 'ids' => $ids, 'cs' => array_map(fn ($m) => $m->criterion, $checks)]) as $r) {
                $keys[$r['task_id']][$r['c']] = $r['issue_keys'];
            }
        }
        foreach ($checks as $m) {
            $why = [];
            $n = $releases->filter(fn ($at) => $at->gt($m->updated_at))->count();
            $n && $why[] = $n === 1 ? 'A release since it was checked' : "$n releases since it was checked";
            if ($m->task_id && $m->task_id !== $task->id && isset($types[$m->task_id])) {
                $new = array_values(array_diff($types[$task->id] ?? [], $types[$m->task_id]));
                $new && $why[] = (count($new) === 1 ? 'A new page type: ' : 'New page types: ').implode(', ', array_slice($new, 0, 3));
                $added = count(array_diff($keys[$task->id][$m->criterion] ?? [], $keys[$m->task_id][$m->criterion] ?? []));
                $added && $why[] = $added === 1 ? 'The scan found a new element on it' : "The scan found $added new elements on it";
            }
            $why && $out[$m->criterion] = $why;
        }

        return $out;
    }

    /**
     * Failures recorded by hand that count for this scan, as rows for the
     * issues list, so they can be given to someone, tracked and sent to GitHub.
     */
    public static function issues(LabTask $task, array $statuses): array
    {
        $out = [];
        $criteria = Registry::criteria();
        foreach (A11yManualCheck::where('site_id', $task->site_id)->where('result', 'fail')->with('user:id,name')->get() as $m) {
            if (! self::applies($m, $task)) {
                continue;
            }
            $key = self::issueKey($m->criterion);
            $name = $criteria[$m->criterion]['name'] ?? $m->criterion;
            $pages = $m->pages ?? [];
            $out[] = ['fingerprint' => $key, 'states' => [], 'rule' => self::RULE, 'kind' => 'fail',
                'help' => "{$m->criterion} $name fails (found by hand)", 'help_url' => self::understanding($m->criterion),
                'criteria' => [$m->criterion], 'impact' => $m->impact ?: 'serious', 'elements' => 0, 'pages' => count($pages),
                'types' => [], 'devices' => [], 'selector' => '', 'html' => '', 'summary' => $m->note ?: 'Recorded as failing by hand.',
                'example_url' => $pages[0] ?? '', 'change' => null, 'status' => $statuses[$key] ?? null, 'shot' => false,
                'byHand' => ['by' => $m->user?->name, 'at' => $m->updated_at->format('j M Y'), 'pages' => $pages, 'tools' => $m->tools]];
        }

        return $out;
    }

    /** W3C's Understanding page for a criterion. */
    public static function understanding(string $criterion): string
    {
        $c = Registry::criteria()[$criterion] ?? null;
        $slug = $c ? strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', $c['name'])) : '';

        return 'https://www.w3.org/WAI/WCAG22/Understanding/'.trim($slug, '-');
    }

    /**
     * Results that expire within WARN_DAYS, or have expired, and those that
     * may be out of date: for the in-app notices and the reminder message.
     *
     * @return array<string, array{level: string, title: string, detail: string, href: ?string, value: float}>
     */
    public static function notices(Site $site, ?ClickHouse $ch = null): array
    {
        $task = Scans::latestDone($site);
        $found = [];
        $criteria = Registry::criteria();
        $all = self::forSite($site->id, $task, $task && $ch ? $ch : null);
        $expiring = array_filter($all, fn ($m) => $m['expiring']);
        $expired = array_filter($all, fn ($m) => $m['expired']);
        $stale = array_filter($all, fn ($m) => $m['stale'] && ! $m['expired']);
        $href = route('site.a11y', $site, false).'#fix';
        $list = fn ($set) => implode(', ', array_map(fn ($c) => "$c ".($criteria[$c]['name'] ?? ''), array_slice(array_keys($set), 0, 6))).(count($set) > 6 ? ' and '.(count($set) - 6).' more' : '');
        if ($expiring) {
            $found['expiring'] = ['level' => 'ni', 'title' => count($expiring) === 1 ? 'A result checked by hand expires soon' : count($expiring).' results checked by hand expire soon',
                'detail' => $list($expiring).'. Check '.(count($expiring) === 1 ? 'it' : 'them').' again to keep '.(count($expiring) === 1 ? 'it' : 'them').' in the grade.', 'href' => $href, 'value' => (float) count($expiring), 'data' => ['criteria' => array_keys($expiring)]];
        }
        if ($expired) {
            $found['expired'] = ['level' => 'poor', 'title' => count($expired) === 1 ? 'A result checked by hand has expired' : count($expired).' results checked by hand have expired',
                'detail' => $list($expired).'. '.(count($expired) === 1 ? 'It no longer counts' : 'They no longer count').' in the grade.', 'href' => $href, 'value' => (float) count($expired), 'data' => ['criteria' => array_keys($expired)]];
        }
        if ($stale) {
            $found['stale'] = ['level' => 'ni', 'title' => count($stale) === 1 ? 'A result checked by hand may be out of date' : count($stale).' results checked by hand may be out of date',
                'detail' => $list($stale).': the site changed since '.(count($stale) === 1 ? 'it was' : 'they were').' checked.', 'href' => $href, 'value' => (float) count($stale), 'data' => ['criteria' => array_keys($stale)]];
        }

        return $found;
    }

    /**
     * Email and webhook people with alerts on when results start to expire
     * or have expired: once per set of criteria, however often this runs.
     * Out-of-date flags stay in the app, since every release would send one.
     */
    public static function remind(Site $site, array $found): array
    {
        $log = [];
        $keep = [];
        foreach (['expiring', 'expired'] as $kind) {
            if (! isset($found[$kind])) {
                continue;
            }
            $key = $kind.'|'.md5(implode(',', $found[$kind]['data']['criteria']));
            $keep[] = $key;
            if (\App\Models\AlertState::where('site_id', $site->id)->where('kind', 'a11y_manual')->where('key', $key)->exists()) {
                continue;
            }
            \App\Models\AlertState::create(['site_id' => $site->id, 'kind' => 'a11y_manual', 'key' => $key, 'title' => mb_substr($found[$kind]['title'], 0, 500), 'missed_at' => now()]);
            $subject = "{$site->name}: ".lcfirst($found[$kind]['title']);
            $text = $found[$kind]['detail']."\n\nResults checked by hand count for ".self::MONTHS." months. Record them again on the Accessibility page:\n".route('site.a11y', $site).'#fix';
            $log[$subject] = \App\Support\Uptime::tell($site, $subject, $text);
        }
        \App\Models\AlertState::where('site_id', $site->id)->where('kind', 'a11y_manual')->whereNotIn('key', $keep ?: [''])->delete();

        return $log;
    }
}
