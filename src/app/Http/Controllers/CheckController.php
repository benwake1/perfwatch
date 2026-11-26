<?php

namespace App\Http\Controllers;

use App\Models\LabTask;
use App\Models\Site;
use App\Support\LabTasks;
use Illuminate\Http\Request;

/**
 * Staging checks from CI, with the site's deploy token:
 *   POST /api/checks  base_url=https://staging.example.com release=$GIT_SHA [a11y=1 | a11y=warn]
 *   GET  /api/checks/{id}         JSON: status, verdict and each page
 *   GET  /api/checks/{id}?wait=1  holds up to 25 s for it to finish
 * Add format=text for "running", "passed" or "failed" and a line per page.
 */
class CheckController extends Controller
{
    private function site(Request $request): ?Site
    {
        $token = (string) $request->bearerToken();

        return $token !== '' ? Site::where('deploy_token', $token)->first() : null;
    }

    public function store(Request $request)
    {
        $site = $this->site($request) ?? abort(response()->json(['error' => 'Unknown deploy token'], 401));
        $data = $request->validate([
            'base_url' => ['required', 'url:http,https', 'max:255'],
            'release' => ['nullable', 'string', 'max:100'],
            'paths' => ['nullable', 'array', 'max:20'],
            'paths.*' => ['string', 'max:500', 'starts_with:/'],
            'devices' => ['nullable', 'array'],
            'devices.*' => ['in:mobile,desktop'],
            'a11y' => ['nullable', \Illuminate\Validation\Rule::in(['0', '1', 'true', 'false', 'warn', 0, 1, true, false])],
        ]);
        if (LabTasks::privateHost((string) parse_url($data['base_url'], PHP_URL_HOST))) {
            return response()->json(['error' => 'That is a private or local address, which the lab can\'t test. Use a public host name.'], 422);
        }
        if (! LabTasks::allowed($site, $data['base_url'])) {
            return response()->json(['error' => 'That host isn’t allowed. Add it under Staging checks in the site’s settings.',
                'allowed' => LabTasks::allowedHosts($site)], 422);
        }
        $task = LabTasks::queueCheck($site, $data['base_url'], $data['release'] ?? null, $data['paths'] ?? null, isset($data['devices']) ? array_values(array_unique($data['devices'])) : null, a11y: $request->input('a11y') === 'warn' ? 'warn' : $request->boolean('a11y'));

        return response()->json([
            'id' => $task->id, 'status' => 'running', 'pages' => $task->expected, 'a11y' => isset($task->spec['a11y']),
            'status_url' => route('api.check', $task), 'report_url' => route('site.check', [$site, $task]),
        ], 202);
    }

    public function show(Request $request, string $id)
    {
        $site = $this->site($request) ?? abort(response()->json(['error' => 'Unknown deploy token'], 401));
        $task = LabTask::where('site_id', $site->id)->where('kind', 'check')->find($id) ?? abort(response()->json(['error' => 'No such check'], 404));

        $until = time() + ($request->boolean('wait') ? 25 : 0);
        while (LabTasks::refresh($task)->status === 'running' && time() < $until) {
            sleep(3);
            $task->refresh();
        }
        $status = $task->status === 'running' ? 'running' : $task->verdict;
        $pages = $task->result['pages'] ?? [];

        if ($request->query('format') === 'text') {
            $lines = [$status, LabTasks::summaryLine($task)];
            foreach ($pages as $p) {
                $lines[] = ($p['passed'] ? 'PASS ' : 'FAIL ')."{$p['path']} ({$p['device']})".($p['problems'] ? ': '.implode('; ', $p['problems']) : '');
            }
            if ($g = $task->result['a11y'] ?? null) {
                foreach ($g['new'] as $i) {
                    $lines[] = 'NEW '.strtoupper($i['impact'])." {$i['path']}: {$i['help']} (".implode(', ', $i['criteria']).", {$i['elements']} ".($i['elements'] === 1 ? 'element' : 'elements').") {$i['selector']}";
                }
                foreach (array_filter($g['errors'], fn ($e) => $e['side'] === 'staging') as $e) {
                    $lines[] = "FAIL {$e['path']} ({$e['device']}): the accessibility scan failed: {$e['error']}";
                }
            }
            $lines[] = 'Report: '.route('site.check', [$site, $task]);

            return response(implode("\n", $lines)."\n", 200, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        return response()->json([
            'id' => $task->id, 'status' => $status, 'summary' => LabTasks::summaryLine($task), 'release' => $task->release,
            'report_url' => route('site.check', [$site, $task]),
            'pages' => array_map(fn ($p) => array_intersect_key($p, array_flip(['path', 'device', 'passed', 'problems', 'values', 'compare'])), $pages),
            'accessibility' => isset($task->result['a11y']) ? array_diff_key($task->result['a11y'], ['task' => 1]) + ['summary' => \App\Support\A11y\Gate::line($task->result['a11y'])]
                : (isset($task->spec['a11y']) ? ['status' => 'running'] : null),
        ]);
    }
}
