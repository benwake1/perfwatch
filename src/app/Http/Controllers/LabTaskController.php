<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SiteShell;
use App\Support\Audit;
use App\Models\LabFlow;
use App\Models\LabTask;
use App\Models\Site;
use App\Support\ClickHouse;
use App\Support\LabBudgets;
use App\Support\LabTasks;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/** Staging checks, experiments and user flows: the pages, and starting them from the dashboard. */
class LabTaskController extends Controller
{
    use SiteShell;

    private function owned(Site $site, LabTask $task, string $kind): LabTask
    {
        abort_unless($task->site_id === $site->id && $task->kind === $kind, 404);

        return LabTasks::refresh($task);
    }

    private function listRow(Site $site, LabTask $t): array
    {
        return [
            'id' => $t->id, 'name' => $t->name, 'release' => $t->release, 'status' => $t->status, 'verdict' => $t->verdict,
            'summary' => LabTasks::summaryLine($t), 'at' => $t->created_at->format('j M Y, H:i'), 'ago' => $t->created_at->diffForHumans(),
            'by' => $t->creator?->name ?? ($t->kind === 'check' && ! $t->created_by ? 'CI' : null),
            'spec' => array_intersect_key($t->spec ?? [], array_flip(['base', 'url', 'device'])),
            'href' => route($t->kind === 'check' ? 'site.check' : 'site.experiment', [$site, $t], false),
        ];
    }

    private function runHref(Site $site, ?string $run): ?string
    {
        return $run ? route('site.lab.debug', [$site, $run], false) : null;
    }

    // Staging checks

    public function checks(Request $request, Site $site)
    {
        [$f, , $common] = $this->setup($request, $site, 'checks', options: false);
        $tasks = LabTask::where('site_id', $site->id)->where('kind', 'check')->with('creator:id,name')->latest()->limit(50)->get();
        $tasks->where('status', 'running')->each(fn ($t) => LabTasks::refresh($t));
        $base = rtrim(config('app.url'), '/');
        $admin = (bool) auth()->user()?->isAdmin();
        $auth = $site->staging_auth;

        return Inertia::render('Checks', $this->shell($f, $common) + [
            'checks' => $tasks->map(fn ($t) => $this->listRow($site, $t))->values(),
            'running' => $tasks->where('status', 'running')->isNotEmpty(),
            'hosts' => LabTasks::allowedHosts($site),
            'paths' => count(array_unique(array_map(fn ($u) => (string) (parse_url($u, PHP_URL_PATH) ?: '/'), $site->lab_urls ?? ['/']))),
            'devices' => $site->lab_devices ?: ['mobile'],
            'budgetCount' => count(LabBudgets::list($site)),
            'runUrl' => auth()->check() ? route('check.store', $site, false) : null,
            // Settings, and the CI snippet with the deploy token, for admins only.
            'staging' => $admin ? [
                'hosts' => implode("\n", $site->staging_hosts ?? []),
                'username' => is_array($auth) ? ($auth['username'] ?? '') : '',
                'hasPassword' => is_array($auth) && ($auth['password'] ?? '') !== '',
                'url' => route('staging.update', $site, false),
                'ci' => self::ciSnippet($base, $site->deploy_token),
                'budgetsUrl' => route('site.settings', $site, false).'#budgets',
            ] : null,
        ]);
    }

    /** A shell step for CI: start a check, wait for it, fail the build if it fails. */
    public static function ciSnippet(string $base, string $token): string
    {
        return <<<SH
        # PerfWatch staging check: fails the build if staging is slower than production or over budget.
        # Set PERFWATCH_TOKEN to: $token
        # Add -d a11y=1 to also fail on serious or critical accessibility issues that production doesn't have.
        STAGING_URL=https://staging.example.com
        ID=\$(curl -fsS -X POST $base/api/checks \\
          -H "Authorization: Bearer \$PERFWATCH_TOKEN" \\
          -d base_url=\$STAGING_URL -d release=\$GIT_SHA | sed -E 's/.*"id":"([^"]+)".*/\\1/')
        while :; do
          OUT=\$(curl -fsS "$base/api/checks/\$ID?wait=1&format=text" -H "Authorization: Bearer \$PERFWATCH_TOKEN")
          [ "\$(echo "\$OUT" | head -1)" != running ] && break
        done
        echo "\$OUT"
        [ "\$(echo "\$OUT" | head -1)" = passed ]
        SH;
    }

    public function check(Request $request, Site $site, LabTask $task)
    {
        $task = $this->owned($site, $task, 'check');
        [$f, , $common] = $this->setup($request, $site, 'checks', options: false);
        $pages = array_map(fn ($p) => $p + ['href' => $this->runHref($site, $p['run_id'] ?: null)], $task->result['pages'] ?? []);

        return Inertia::render('Check', $this->shell($f, $common) + [
            'check' => $this->listRow($site, $task->load('creator:id,name')) + ['expected' => $task->expected, 'paths' => $task->spec['paths'] ?? [], 'devices' => $task->spec['devices'] ?? []],
            'pages' => $pages,
            'a11y' => $this->gate($site, $task),
            'listUrl' => route('site.checks', $site, false),
        ]);
    }

    /** The accessibility step of a check: progress while it runs, then what's new on staging. */
    private function gate(Site $site, LabTask $task): ?array
    {
        $id = $task->spec['a11y'] ?? null;
        if (! $id) {
            return null;
        }
        if ($r = $task->result['a11y'] ?? null) {
            return ['running' => false, 'summary' => \App\Support\A11y\Gate::line($r)] + $r;
        }
        $gate = LabTask::where('site_id', $site->id)->find($id);

        return ['running' => true, 'scanned' => $gate ? \App\Support\A11y\Scans::done($gate, \App\Support\ClickHouse::make()) : 0, 'expected' => $gate?->expected ?? 0];
    }

    public function storeCheck(Request $request, Site $site)
    {
        $task = LabTasks::startCheck($site, $request->all(), $request->user());

        return redirect()->route('site.check', [$site, $task])->with('status', 'Check queued. Results arrive page by page over the next few minutes.');
    }

    /** Staging hosts, and the HTTP auth (basic or digest) the worker answers for them. */
    public function updateStaging(Request $request, Site $site)
    {
        $data = $request->validate([
            'hosts' => ['nullable', 'string', 'max:2000'],
            'username' => ['nullable', 'string', 'max:200'],
            'password' => ['nullable', 'string', 'max:500'],
            'remove_auth' => ['nullable', 'boolean'],
        ]);
        $hosts = [];
        foreach (array_filter(array_map('trim', preg_split('/[\s,]+/', (string) ($data['hosts'] ?? '')))) as $h) {
            // Accept a pasted URL as well as a bare host.
            $host = strtolower(str_contains($h, '://') ? (string) parse_url($h, PHP_URL_HOST) : explode('/', $h)[0]);
            $host = preg_replace('/:\d+$/', '', $host);
            if (! preg_match('/^[a-z0-9.-]+$/', $host) || ! str_contains($host, '.') && $host !== 'localhost') {
                throw ValidationException::withMessages(['hosts' => "\"$h\" isn't a host name, like staging.example.com."]);
            }
            if (LabTasks::privateHost($host)) {
                throw ValidationException::withMessages(['hosts' => "\"$host\" is a private or local address, which the lab can't test. Use a public host name; if your staging really is on a private network, an admin can set LAB_ALLOW_PRIVATE_HOSTS."]);
            }
            $hosts[] = $host;
        }
        $hosts = array_values(array_unique($hosts));

        $auth = is_array($site->staging_auth) ? $site->staging_auth : [];
        if ($request->boolean('remove_auth')) {
            $auth = null;
        } else {
            $user = trim((string) ($data['username'] ?? ''));
            $auth = $user === '' ? null : ['username' => $user, 'password' => ($data['password'] ?? '') !== '' ? $data['password'] : ($auth['password'] ?? '')];
        }
        $hadAuth = ! empty($site->staging_auth);
        $oldHosts = $site->staging_hosts ?? [];
        $site->update(['staging_hosts' => $hosts ?: null, 'staging_auth' => $auth]);
        // Ingest leaves out page views from staging hosts, so it needs the new list.
        \Illuminate\Support\Facades\Cache::forget("perf:site:{$site->public_key}");
        Audit::record('staging.updated', $site, Audit::diff(['hosts' => $oldHosts], ['hosts' => $hosts]) + ($hadAuth || $auth ? ['auth' => $request->boolean('remove_auth') ? 'removed' : ($auth ? Audit::REDACTED : null)] : []));

        return back()->with('status', 'Staging settings saved.'.($auth && ! $hosts ? ' Add a staging host too: the login is only ever sent to those.' : ''));
    }

    // Experiments

    public function experiments(Request $request, Site $site)
    {
        [$f, $m, $common] = $this->setup($request, $site, 'experiments', options: false);
        $tasks = LabTask::where('site_id', $site->id)->where('kind', 'experiment')->with('creator:id,name')->latest()->limit(50)->get();
        $tasks->where('status', 'running')->each(fn ($t) => LabTasks::refresh($t));

        // Starting points from the latest lab tests: each page's LCP image, to try preloading.
        $pages = [];
        foreach ($m->labVsField() as $r) {
            if (($r['runs_total'] ?? 0) > 0) {
                $pages[] = ['url' => $r['url'], 'device' => $r['device'], 'lcpImage' => self::lcpImage((string) ($r['lcp_element'] ?? ''), $r['url'])];
            }
        }

        return Inertia::render('Experiments', $this->shell($f, $common) + [
            'experiments' => $tasks->map(fn ($t) => $this->listRow($site, $t))->values(),
            'running' => $tasks->where('status', 'running')->isNotEmpty(),
            'pages' => $pages,
            'hosts' => LabTasks::allowedHosts($site),
            'storeUrl' => auth()->check() ? route('experiment.store', $site, false) : null,
            'prefill' => array_filter(['url' => $request->query('url'), 'device' => $request->query('device'), 'block' => $request->query('block')]),
        ]);
    }

    /** The image URL in a lab run's LCP element snippet, made absolute. */
    public static function lcpImage(string $snippet, string $page): ?string
    {
        if (! preg_match('/<img\b[^>]*\bsrc="([^"]+)"/i', $snippet, $m) && ! preg_match('/url\(["\']?([^"\')]+)/i', $snippet, $m)) {
            return null;
        }
        $src = html_entity_decode($m[1]);
        if (str_starts_with($src, 'data:')) {
            return null;
        }
        if (preg_match('~^https?://~i', $src)) {
            return $src;
        }
        $p = parse_url($page);
        $origin = ($p['scheme'] ?? 'https').'://'.($p['host'] ?? '').(isset($p['port']) ? ':'.$p['port'] : '');
        if (str_starts_with($src, '//')) {
            return ($p['scheme'] ?? 'https').':'.$src;
        }
        if (str_starts_with($src, '/')) {
            return $origin.$src;
        }
        $dir = preg_replace('~/[^/]*$~', '/', $p['path'] ?? '/');

        return $origin.$dir.$src;
    }

    public function experiment(Request $request, Site $site, LabTask $task)
    {
        $task = $this->owned($site, $task, 'experiment');
        [$f, , $common] = $this->setup($request, $site, 'experiments', options: false);
        $r = $task->result ?? [];

        return Inertia::render('Experiment', $this->shell($f, $common) + [
            'experiment' => $this->listRow($site, $task->load('creator:id,name')) + ['block' => $task->spec['block'] ?? [], 'html' => $task->spec['html'] ?? (object) []],
            'changes' => $r['changes'] ?? null,
            'before' => isset($r['before']) ? ['href' => $this->runHref($site, $r['before']['run_id'] ?? null), 'error' => $r['before']['error'] ?? '', 'lcp_element' => $r['before']['lcp_element'] ?? ''] : null,
            'after' => isset($r['after']) ? ['href' => $this->runHref($site, $r['after']['run_id'] ?? null), 'error' => $r['after']['error'] ?? '', 'lcp_element' => $r['after']['lcp_element'] ?? ''] : null,
            'listUrl' => route('site.experiments', $site, false),
            'againUrl' => route('site.experiments', $site, false).'?'.http_build_query(['url' => $task->spec['url'] ?? '', 'device' => $task->spec['device'] ?? '']),
        ]);
    }

    public function storeExperiment(Request $request, Site $site)
    {
        $task = LabTasks::startExperiment($site, $request->all(), $request->user());

        return redirect()->route('site.experiment', [$site, $task])->with('status', 'Experiment queued: six runs, taking turns, usually 2 to 4 minutes.');
    }

    // User flows

    public function flows(Request $request, Site $site)
    {
        [$f, , $common] = $this->setup($request, $site, 'flows', options: false);
        $flows = LabFlow::where('site_id', $site->id)->orderBy('name')->get();
        $runs = $flows->isEmpty() ? [] : self::flowRuns($site, $flows->map->taskId()->all(), ClickHouse::make());
        $admin = (bool) auth()->user()?->isAdmin();

        return Inertia::render('Flows', $this->shell($f, $common) + [
            'flows' => $flows->map(fn ($fl) => [
                'id' => $fl->id, 'name' => $fl->name, 'devices' => $fl->devices ?: ['mobile'], 'steps' => $admin ? ($fl->steps ?? []) : self::maskTyped($fl->steps ?? []), 'enabled' => $fl->enabled,
                'runs' => array_map(fn ($r) => $r + ['steps' => array_map(fn ($s) => $s + ['href' => $this->runHref($site, $s['run_id'] ?: null)], $r['steps'])],
                    $runs[$fl->taskId()] ?? []),
                'updateUrl' => $admin ? route('flow.update', [$site, $fl], false) : null,
                'destroyUrl' => $admin ? route('flow.destroy', [$site, $fl], false) : null,
                'runUrl' => auth()->check() ? route('flow.run', [$site, $fl], false) : null,
            ])->values(),
            'storeUrl' => $admin ? route('flow.store', $site, false) : null,
            'actions' => LabFlow::ACTIONS,
            'origin' => $site->origin,
            'interval' => (int) $site->lab_interval_minutes,
        ]);
    }

    /** What a flow types can be a staging password: only admins (who edit flows) see it. */
    public static function maskTyped(array $steps): array
    {
        return array_map(fn ($s) => ($s['action'] ?? null) === 'type' && ($s['text'] ?? '') !== '' ? ['text' => '••••••'] + $s : $s, $steps);
    }

    /**
     * The last 30 days of each flow's runs, newest first, steps in order:
     * task_id => [{id, device, at, error, steps: [...]}].
     */
    public static function flowRuns(Site $site, array $taskIds, ClickHouse $ch, int $perFlow = 20): array
    {
        $rows = $ch->select("
            SELECT task_id, variant AS flow_run, device, formatDateTime(run_at, '%Y-%m-%d %H:%i') AS at, step, step_name, step_kind,
                url, score, lcp, cls, tbt, inp, fcp, page_bytes, error, run_id
            FROM lab_task_runs
            WHERE site_id = {site:UInt32} AND task_kind = 'flow' AND task_id IN {ids:Array(String)} AND run_at >= now() - INTERVAL 30 DAY
            ORDER BY run_at DESC, step
            LIMIT 5000
        ", ['site' => $site->id, 'ids' => array_values($taskIds)]);
        $out = [];
        foreach ($rows as $r) {
            $key = $r['task_id'];
            $run = $r['flow_run'];
            $out[$key][$run] ??= ['id' => $run, 'device' => $r['device'], 'at' => $r['at'], 'error' => '', 'steps' => []];
            if ($r['step_kind'] === 'error') {
                $out[$key][$run]['error'] = $r['error'];

                continue;
            }
            $out[$key][$run]['steps'][] = array_intersect_key($r, array_flip(['step', 'step_name', 'step_kind', 'url', 'score', 'lcp', 'cls', 'tbt', 'inp', 'fcp', 'page_bytes', 'run_id']));
        }

        return array_map(fn ($runs) => array_slice(array_values($runs), 0, $perFlow), $out);
    }

    private function flowData(Request $request, Site $site): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'devices' => ['required', 'array', 'min:1'],
            'devices.*' => [Rule::in(['mobile', 'desktop'])],
            'enabled' => ['nullable', 'boolean'],
            'steps' => ['required', 'array', 'min:1', 'max:20'],
            'steps.*.action' => ['required', Rule::in(LabFlow::ACTIONS)],
            'steps.*.name' => ['nullable', 'string', 'max:100'],
            'steps.*.url' => ['nullable', 'string', 'max:500'],
            'steps.*.selector' => ['nullable', 'string', 'max:500'],
            'steps.*.text' => ['nullable', 'string', 'max:500'],
            'steps.*.navigates' => ['nullable', 'boolean'],
        ]);
        $steps = [];
        foreach ($data['steps'] as $i => $s) {
            $n = $i + 1;
            $step = ['action' => $s['action']] + array_filter(['name' => trim((string) ($s['name'] ?? ''))]);
            if ($s['action'] === 'visit') {
                $url = trim((string) ($s['url'] ?? ''));
                if (str_starts_with($url, '/')) {
                    $url = rtrim($site->origin, '/').$url;
                }
                if (filter_var($url, FILTER_VALIDATE_URL)) {
                    try {
                        LabTasks::assertPublic($url, "steps.$i.url");
                    } catch (ValidationException $e) {
                        throw ValidationException::withMessages(["steps.$i.url" => "Step $n: ".$e->errors()["steps.$i.url"][0]]);
                    }
                }
                if (! filter_var($url, FILTER_VALIDATE_URL) || ! LabTasks::allowed($site, $url)) {
                    throw ValidationException::withMessages(["steps.$i.url" => "Step $n: a page on ".implode(', ', LabTasks::allowedHosts($site)).', like / or '.rtrim($site->origin, '/').'/basket.']);
                }
                $step['url'] = $url;
            } else {
                $sel = trim((string) ($s['selector'] ?? ''));
                if ($sel === '') {
                    throw ValidationException::withMessages(["steps.$i.selector" => "Step $n: which element? A CSS selector, like #search or button.add-to-basket."]);
                }
                $step['selector'] = $sel;
                if ($s['action'] === 'type') {
                    $step['text'] = (string) ($s['text'] ?? '');
                }
                if ($s['action'] === 'click' && ! empty($s['navigates'])) {
                    $step['navigates'] = true;
                }
            }
            $steps[] = $step;
        }
        if ($steps[0]['action'] !== 'visit') {
            throw ValidationException::withMessages(['steps.0.action' => 'A flow starts by opening a page.']);
        }

        return ['name' => $data['name'], 'devices' => array_values(array_unique($data['devices'])), 'enabled' => $request->boolean('enabled', true), 'steps' => $steps];
    }

    public function storeFlow(Request $request, Site $site)
    {
        $data = $this->flowData($request, $site);
        $flow = $site->flows()->create($data);
        Audit::record('flow.created', $flow, ['name' => $data['name'], 'devices' => $data['devices'], 'steps' => count($data['steps'])]);

        return back()->with('status', 'Flow saved. It runs with the scheduled lab tests, or press Run now.');
    }

    public function updateFlow(Request $request, Site $site, LabFlow $flow)
    {
        abort_unless($flow->site_id === $site->id, 404);
        $data = $this->flowData($request, $site);
        Audit::record('flow.updated', $flow, ['name' => $data['name'], 'devices' => $data['devices'], 'enabled' => $data['enabled'], 'steps' => count($data['steps'])]);
        $flow->update($data);

        return back()->with('status', 'Flow saved.');
    }

    public function destroyFlow(Site $site, LabFlow $flow)
    {
        abort_unless($flow->site_id === $site->id, 404);
        Audit::record('flow.deleted', $flow, ['name' => $flow->name]);
        $flow->delete();

        return back()->with('status', 'Flow removed. Its past results age out on their own.');
    }

    public function runFlow(Site $site, LabFlow $flow)
    {
        abort_unless($flow->site_id === $site->id, 404);
        $n = LabTasks::queueFlows($site, $flow);

        return back()->with('status', $n ? 'Queued. Results appear here in a few minutes.' : 'Nothing to run: the flow needs a page to open first.');
    }
}
