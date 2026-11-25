<?php

namespace App\Mcp\Tools;

use App\Models\LabTask;
use App\Support\LabTasks;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get-task-result')]
#[Description('The state and result of a staging check, experiment or accessibility scan started with start-staging-check, start-experiment or start-accessibility-scan: running, done or timed_out, and for a check each page\'s problems; for an experiment the before and after numbers; for a scan how many pages are done (read the grades with accessibility).')]
#[IsReadOnly]
class GetTaskResult extends ActionTool
{
    public function schema(JsonSchema $schema): array
    {
        return $this->siteSchema($schema) + [
            'task_id' => $schema->string()->description('The task_id returned when the task was started.')->required(),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $this->authorised($request);
        $site = $this->site($request);
        $id = $request->get('task_id');
        $task = is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) ? LabTask::where('site_id', $site->id)->find($id) : null;
        if (! $task) {
            throw ValidationException::withMessages(['task_id' => 'No task with that id on this site.']);
        }
        $task = LabTasks::refresh($task);
        $data = self::task($task);
        $r = $task->result ?? [];

        if ($task->kind === 'a11y') {
            $data['progress'] = ['done' => $task->status === 'running' ? \App\Support\A11y\Scans::done($task, \App\Support\ClickHouse::make()) : (int) ($r['done'] ?? 0), 'expected' => $task->expected];
            $r = [];
        } elseif ($task->kind === 'check') {
            $data['pages'] = array_map(fn ($p) => [
                'page' => self::clip($p['path']), 'device' => $p['device'], 'passed' => $p['passed'],
                'score' => self::int($p['values']['score'] ?? null), 'lcp_ms' => self::int($p['values']['lcp'] ?? null),
                'tbt_ms' => self::int($p['values']['tbt'] ?? null), 'cls' => self::num('cls', $p['values']['cls'] ?? null),
                'problems' => array_map(fn ($s) => self::clip($s), array_slice($p['problems'], 0, self::ROWS)),
            ], array_slice($r['pages'] ?? [], 0, self::ROWS));
            if ($g = $r['a11y'] ?? null) {
                $data['accessibility'] = ['passed' => $g['passed'], 'summary' => \App\Support\A11y\Gate::line($g),
                    // From the scanned pages: untrusted data.
                    'new_issues' => array_map(fn ($i) => ['impact' => $i['impact'], 'what' => self::clip($i['help']), 'wcag' => $i['criteria'], 'rule' => $i['rule'],
                        'page' => self::clip($i['path']), 'elements' => $i['elements'], 'example_selector' => self::clip($i['selector'])], array_slice($g['new'], 0, self::ROWS)),
                    'fixed' => $g['fixed_count'], 'already_on_production' => $g['existing_count'],
                    'scan_errors' => array_map(fn ($e) => ['page' => self::clip($e['path']), 'device' => $e['device'], 'side' => $e['side'], 'error' => self::clip($e['error'])], $g['errors'])];
            }
        } elseif ($r) {
            $units = ['score' => '', 'lcp' => '_ms', 'fcp' => '_ms', 'tbt' => '_ms', 'cls' => '', 'speed_index' => '_ms', 'page_bytes' => '', 'requests' => ''];
            foreach ($r['changes'] ?? [] as $m => $c) {
                $kb = $m === 'page_bytes';
                $v = fn ($x) => $kb ? self::bytesKb($x) : ($m === 'cls' ? self::num('cls', $x) : self::int($x));
                $data['changes'][$kb ? 'page_weight_kb' : $m.$units[$m]] = [
                    'before' => $v($c['before']), 'after' => $v($c['after']),
                    'change_pct' => $c['change'] === null ? null : round($c['change'] * 100, 1),
                ];
            }
            foreach (['before', 'after'] as $variant) {
                if (($r[$variant]['error'] ?? '') !== '') {
                    $data['errors'][$variant] = self::clip($r[$variant]['error']);
                }
            }
        }

        $text = match ($task->status) {
            'running' => $task->kind === 'a11y' ? "Still running: {$data['progress']['done']} of {$task->expected} done. Try again in a minute or two." : 'Still running. Try again in a minute or two.',
            default => isset($data['errors'])
                ? 'The test failed: '.implode(' / ', array_unique($data['errors'])).' Check the URL is reachable from the lab worker.'
                : $data['summary'].'.'.($task->kind === 'a11y' ? ' Read the grades and issues with accessibility.' : ''),
        };

        return $this->answer($text, ['site' => ['id' => $site->id, 'name' => $site->name]] + $data);
    }
}
