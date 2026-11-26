<?php

namespace App\Support\A11y;

use App\Models\A11yIssueStatus;
use App\Models\LabTask;
use App\Models\Site;
use App\Support\ClickHouse;

/**
 * Issue statuses: someone is fixing it, it isn't a real problem (a false
 * positive: left out of the grade and the release check), it's accepted
 * for now (graded, but doesn't stop a release), or, for an element flagged
 * to check, a person checked it and it passes. Keyed by the issue id the
 * list shows, so a status follows the issue from scan to scan.
 */
class Statuses
{
    public const ALL = [
        'in_progress' => 'Being fixed',
        'false_positive' => 'Not a real problem',
        'accepted' => 'Accepted for now',
        // For an element the scan flagged to check: a person looked and it's fine.
        'checked' => 'Checked: passes',
    ];

    /** Issues the grade leaves out. */
    public const NOT_GRADED = ['false_positive', 'checked'];

    /** Issues that don't stop a release. */
    public const NOT_BLOCKING = ['false_positive', 'accepted', 'checked'];

    /** @return array<string, array{status: string, label: string, note: ?string, by: ?string, at: string, assignee: ?array{id: int, name: string}}> */
    public static function forSite(int $siteId): array
    {
        return A11yIssueStatus::where('site_id', $siteId)->with(['user:id,name', 'assignee:id,name'])->get()
            ->mapWithKeys(fn ($s) => [$s->issue_key => ['status' => $s->status, 'label' => self::ALL[$s->status] ?? $s->status,
                'note' => $s->note, 'by' => $s->user?->name, 'at' => $s->updated_at->format('j M Y'),
                'assignee' => $s->assignee ? ['id' => $s->assignee->id, 'name' => $s->assignee->name] : null]])->all();
    }

    /**
     * Move marks whose issue id changed to the issue's new id. An id can change
     * when the scanner names elements differently (a longer path, say): the
     * element is the same, so the mark should stay with it. A mark whose issue
     * isn't in this scan is matched, through the scan before, to an element
     * with the same rule, page, device and HTML here; it moves only when that
     * gives exactly one new id with no mark of its own. Returns how many moved.
     */
    public static function carryOver(LabTask $task, ClickHouse $ch): int
    {
        $marks = A11yIssueStatus::where('site_id', $task->site_id)->get()->keyBy('issue_key');
        if ($marks->isEmpty()) {
            return 0;
        }
        $key = Scans::KEY;
        $site = ['site' => $task->site_id, 'task' => $task->id];
        $now = array_column($ch->select("SELECT DISTINCT $key AS k FROM a11y_instances WHERE site_id = {site:UInt32} AND task_id = {task:String}", $site), 'k');
        $lost = array_values(array_diff($marks->keys()->all(), $now));
        $before = LabTask::where('site_id', $task->site_id)->where('kind', 'a11y')->whereIn('status', ['done', 'timed_out'])
            ->where('id', '!=', $task->id)->where('created_at', '<', $task->created_at)->latest()->first();
        if (! $lost || ! $before) {
            return 0;
        }
        $sig = fn ($r) => implode("\x1f", [$r['rule'], $r['url'], $r['device'], $r['html']]);
        $old = $ch->select("SELECT $key AS k, rule, url, device, html FROM a11y_instances
            WHERE site_id = {site:UInt32} AND task_id = {before:String} AND $key IN {lost:Array(String)} LIMIT 50 BY k",
            $site + ['before' => $before->id, 'lost' => $lost]);
        if (! $old) {
            return 0;
        }
        // Only ids new in this scan can take a mark over: an element that was there before under its own id is a different element.
        $new = [];
        foreach ($ch->select("SELECT $key AS k, rule, url, device, html FROM a11y_instances
            WHERE site_id = {site:UInt32} AND task_id = {task:String} AND rule IN {rules:Array(String)}
                AND $key NOT IN (SELECT $key FROM a11y_instances WHERE site_id = {site:UInt32} AND task_id = {before:String})",
            $site + ['before' => $before->id, 'rules' => array_values(array_unique(array_column($old, 'rule')))]) as $r) {
            $new[$sig($r)][$r['k']] = true;
        }
        $targets = [];
        foreach ($old as $r) {
            foreach (array_keys($new[$sig($r)] ?? []) as $k) {
                $targets[$r['k']][$k] = true;
            }
        }
        $moved = 0;
        foreach ($targets as $from => $to) {
            $to = array_keys($to);
            if (count($to) !== 1 || $marks->has($to[0])) {
                continue;
            }
            $marks[$from]->update(['issue_key' => $to[0]]);
            $marks->put($to[0], $marks[$from]);
            $moved++;
        }

        return $moved;
    }

    /** @return list<string> issue keys with one of these statuses */
    public static function keys(int $siteId, array $statuses): array
    {
        return A11yIssueStatus::where('site_id', $siteId)->whereIn('status', $statuses)->pluck('issue_key')->all();
    }

    /**
     * Which checks people most often mark "not a real problem", across every
     * site: per rule, the issues marked so and the failing issues in each
     * site's latest scan. A rule near the top is one to make stricter, or a hint.
     *
     * @return list<array{rule: string, marked: int, found: int}>
     */
    public static function noisy(ClickHouse $ch, int $min = 1): array
    {
        $key = Scans::KEY;
        $marked = [];
        $found = [];
        foreach (A11yIssueStatus::where('status', 'false_positive')->get(['site_id', 'issue_key'])->groupBy('site_id') as $siteId => $rows) {
            foreach ($ch->select("SELECT rule, uniqExact($key) AS n FROM a11y_instances WHERE site_id = {site:UInt32} AND $key IN {keys:Array(String)} GROUP BY rule",
                ['site' => $siteId, 'keys' => $rows->pluck('issue_key')->all()]) as $r) {
                $marked[$r['rule']] = ($marked[$r['rule']] ?? 0) + (int) $r['n'];
            }
        }
        if (! $marked) {
            return [];
        }
        foreach (Site::all() as $site) {
            if (! $task = Scans::latestDone($site)) {
                continue;
            }
            foreach ($ch->select("SELECT rule, uniqExact($key) AS n FROM a11y_instances WHERE site_id = {site:UInt32} AND task_id = {task:String} AND kind = 'fail' GROUP BY rule",
                ['site' => $task->site_id, 'task' => $task->id]) as $r) {
                $found[$r['rule']] = ($found[$r['rule']] ?? 0) + (int) $r['n'];
            }
        }

        return collect($marked)->filter(fn ($n) => $n >= $min)->sortDesc()
            ->map(fn ($n, $rule) => ['rule' => $rule, 'marked' => $n, 'found' => $found[$rule] ?? 0])->values()->all();
    }
}
