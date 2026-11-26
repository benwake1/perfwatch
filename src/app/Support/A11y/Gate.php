<?php

namespace App\Support\A11y;

use App\Models\LabTask;
use App\Support\ClickHouse;
use App\Support\LabTasks;
use Illuminate\Support\Facades\Redis;

/**
 * The accessibility step of a staging check: the check's paths are scanned on
 * staging and on production in one task (kind a11y_check, kept out of the
 * site's scan history), and the check fails only on serious or critical
 * failures of the site's target WCAG level that staging has and production
 * doesn't, so problems already live don't block a release. Guidance only,
 * not legal advice.
 */
class Gate
{
    public const KIND = 'a11y_check';

    public const BLOCKING = ['serious', 'critical'];

    /** A staging issue a production scan found this recently, on any page, isn't new. */
    public const ELSEWHERE_DAYS = 30;

    /** New issues listed in a result, at most. */
    private const LIST = 25;

    /** $mode: 'fail' stops the release on new issues; 'warn' only reports them. */
    public static function queue(LabTask $check, string $mode = 'fail'): LabTask
    {
        $site = $check->site;
        $base = rtrim($check->spec['base'], '/');
        $origin = rtrim($site->origin, '/');
        $sides = $base === $origin ? [$base] : [$base, $origin];
        $devices = $check->spec['devices'];
        $templates = $site->templates->map(fn ($t) => ['pattern' => $t->pattern, 'name' => $t->name])->all();

        $task = LabTask::create([
            'site_id' => $site->id, 'kind' => self::KIND, 'name' => 'Accessibility: '.$check->name,
            'spec' => ['check' => $check->id, 'base' => $base, 'origin' => $origin, 'paths' => $check->spec['paths'], 'devices' => $devices, 'trigger' => 'check', 'mode' => $mode === 'warn' ? 'warn' : 'fail'],
            'expected' => count($check->spec['paths']) * count($devices) * count($sides), 'release' => $check->release, 'created_by' => $check->created_by,
        ]);
        $jobs = [];
        foreach ($check->spec['paths'] as $path) {
            // The same page type on both sides, so an element's fingerprint matches across them.
            $type = \App\Support\BeaconRow::template($templates, (string) (parse_url($path, PHP_URL_PATH) ?: '/'));
            foreach ($sides as $side) {
                $url = $side.'/'.ltrim($path, '/');
                foreach ($devices as $device) {
                    $jobs[] = json_encode(['task_id' => $task->id, 'site_id' => $site->id, 'url' => $url, 'device' => $device, 'page_type' => $type,
                        'auth' => LabTasks::authFor($site, $url), 'interact' => $site->a11y_interact !== false, 'flashes' => (bool) $site->a11y_flashes, 'queued_at' => now()->toIso8601String()], JSON_UNESCAPED_SLASHES);
                }
            }
        }
        foreach (array_chunk($jobs, 200) as $chunk) {
            Redis::rpush(config('perf.a11y_queue'), ...$chunk);
        }

        return $task;
    }

    /**
     * Staging against production: the blocking failures only staging has,
     * those only production has (fixed by the release), and pages that
     * couldn't be scanned.
     */
    public static function judge(LabTask $gate, ?ClickHouse $ch = null): array
    {
        $ch ??= ClickHouse::make();
        $base = $gate->spec['base'].'/';
        $same = $gate->spec['base'] === $gate->spec['origin'];
        $params = ['site' => $gate->site_id, 'task' => $gate->id, 'base' => $base];

        $key = Scans::KEY;
        $rows = $same ? [] : $ch->select("
            SELECT $key AS issue_key, any(rule) AS rule_id, any(help) AS help_text, any(help_url) AS help_link, any(criteria) AS wcag,
                max(multiIf(impact = 'critical', 4, impact = 'serious', 3, impact = 'moderate', 2, 1)) AS severity,
                max(startsWith(url, {base:String})) AS on_staging, min(startsWith(url, {base:String})) AS only_staging,
                countIf(startsWith(url, {base:String})) AS staging_elements, uniqExactIf(path, startsWith(url, {base:String})) AS staging_pages,
                anyIf(selector, startsWith(url, {base:String})) AS sel, anyIf(html, startsWith(url, {base:String})) AS snippet,
                anyIf(path, startsWith(url, {base:String})) AS example_path, groupUniqArrayIf(device, startsWith(url, {base:String})) AS devs
            FROM a11y_instances WHERE site_id = {site:UInt32} AND task_id = {task:String} AND kind = 'fail'
            GROUP BY issue_key
            ORDER BY severity DESC, staging_pages DESC, staging_elements DESC", $params);
        $impact = fn ($r) => ['minor', 'moderate', 'serious', 'critical'][(int) $r['severity'] - 1] ?? 'minor';
        // Only the site's target counts: an AAA-only or best-practice rule doesn't stop an AA site's release.
        $target = Registry::siteTarget($gate->site);
        $inTarget = array_flip(Registry::criteriaFor(...explode('-', $target)));
        $blocking = fn ($r) => in_array($impact($r), self::BLOCKING, true) && array_intersect_key(array_flip($r['wcag']), $inTarget);

        // Not blocking: issues people marked accepted or not a real problem, and ones a recent
        // production scan found on other pages (the staging pages had different content, not new code).
        $ignored = array_flip(Statuses::keys($gate->site_id, Statuses::NOT_BLOCKING));
        $candidates = array_values(array_filter(array_column(array_filter($rows, fn ($r) => (int) $r['only_staging']), 'issue_key')));
        $elsewhere = $candidates ? array_flip(array_column($ch->select("
            SELECT DISTINCT $key AS issue_key FROM a11y_instances
            WHERE site_id = {site:UInt32} AND kind = 'fail' AND run_at >= now() - INTERVAL {days:UInt32} DAY AND NOT startsWith(url, {base:String})
                AND task_id != {task:String} AND $key IN {keys:Array(String)}", $params + ['days' => self::ELSEWHERE_DAYS, 'keys' => $candidates]), 'issue_key')) : [];

        $new = $fixed = [];
        $stillCount = $acceptedCount = $elsewhereCount = 0;
        foreach ($rows as $r) {
            if ((int) $r['only_staging'] && $blocking($r) && isset($ignored[$r['issue_key']])) {
                $acceptedCount++;
            } elseif ((int) $r['only_staging'] && $blocking($r) && isset($elsewhere[$r['issue_key']])) {
                $elsewhereCount++;
            } elseif ((int) $r['only_staging'] && $blocking($r)) {
                $new[] = ['fingerprint' => $r['issue_key'], 'rule' => $r['rule_id'], 'help' => $r['help_text'], 'help_url' => $r['help_link'],
                    'criteria' => $r['wcag'], 'impact' => $impact($r), 'pages' => (int) $r['staging_pages'], 'elements' => (int) $r['staging_elements'],
                    'path' => $r['example_path'] ?: '/', 'devices' => $r['devs'], 'selector' => $r['sel'], 'html' => $r['snippet']];
            } elseif (! (int) $r['on_staging'] && $blocking($r)) {
                $fixed[] = ['rule' => $r['rule_id'], 'help' => $r['help_text'], 'impact' => $impact($r)];
            } elseif ((int) $r['on_staging'] && $blocking($r)) {
                $stillCount++;
            }
        }

        $scans = $ch->select("
            SELECT path, device, startsWith(url, {base:String}) AS staging, error FROM a11y_scans
            WHERE site_id = {site:UInt32} AND task_id = {task:String}", $params);
        $errors = [];
        foreach ($scans as $s) {
            if ($s['error'] !== '') {
                $errors[] = ['path' => $s['path'] ?: '/', 'device' => $s['device'], 'side' => (int) $s['staging'] ? 'staging' : 'production', 'error' => mb_substr($s['error'], 0, 200)];
            }
        }
        $complete = count($scans) >= $gate->expected;
        $stagingErrors = array_filter($errors, fn ($e) => $e['side'] === 'staging');
        $warn = ($gate->spec['mode'] ?? 'fail') === 'warn';

        return [
            'task' => $gate->id, 'status' => $gate->status, 'compared' => ! $same, 'target' => $target,
            'passed' => $warn || ($complete && ! $new && ! $stagingErrors),
            'would_fail' => ! ($complete && ! $new && ! $stagingErrors), 'warn' => $warn,
            'new' => array_slice($new, 0, self::LIST), 'new_count' => count($new),
            'fixed' => array_slice($fixed, 0, self::LIST), 'fixed_count' => count($fixed),
            'existing_count' => $stillCount, 'elsewhere_count' => $elsewhereCount, 'accepted_count' => $acceptedCount,
            'errors' => $errors, 'scanned' => count($scans), 'expected' => $gate->expected,
        ];
    }

    /** One line for CI logs and the check summary. */
    public static function line(array $g): string
    {
        if (! $g['compared']) {
            return 'Accessibility: staging is production, so there was nothing to compare';
        }
        if ($g['scanned'] < $g['expected']) {
            return "Accessibility: only {$g['scanned']} of {$g['expected']} page scans finished";
        }
        $errors = count(array_filter($g['errors'], fn ($e) => $e['side'] === 'staging'));

        $at = isset($g['target']) ? ' at '.(Registry::targets()[$g['target']]['label'] ?? $g['target']) : '';

        return 'Accessibility'.$at.': '.($g['new_count'] ? "{$g['new_count']} new serious or critical ".($g['new_count'] === 1 ? 'issue' : 'issues') : 'no new serious or critical issues')
            .($errors ? ", $errors staging ".($errors === 1 ? 'page' : 'pages').' couldn’t be scanned' : '')
            .($g['fixed_count'] ? ", {$g['fixed_count']} fixed" : '')
            .($g['existing_count'] ? ", {$g['existing_count']} already on production" : '')
            .(($g['elsewhere_count'] ?? 0) ? ", {$g['elsewhere_count']} found on other production pages" : '')
            .(($g['accepted_count'] ?? 0) ? ", {$g['accepted_count']} marked accepted or not a real problem" : '')
            .(($g['warn'] ?? false) && ($g['would_fail'] ?? false) ? ' (reported only: the check is set to warn)' : '');
    }
}
