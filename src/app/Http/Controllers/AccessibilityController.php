<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SiteShell;
use App\Models\LabTask;
use App\Models\Site;
use App\Support\A11y\Registry;
use App\Support\A11y\Scans;
use App\Support\A11y\UrlImport;
use App\Support\Audit;
use App\Support\ClickHouse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Accessibility: automated WCAG checks of the site's pages, graded against
 * each WCAG version and level and the laws the site is checked against, and
 * the elements to fix. Guidance only, not legal advice.
 */
class AccessibilityController extends Controller
{
    use SiteShell;

    private function task(Request $request, Site $site): ?LabTask
    {
        $id = (string) $request->query('scan', '');
        $q = LabTask::where('site_id', $site->id)->where('kind', 'a11y');
        if ($id !== '' && Str::isUuid($id)) {
            return (clone $q)->whereKey($id)->first() ?? abort(404);
        }

        return $q->whereIn('status', ['done', 'timed_out'])->latest()->first();
    }

    public function show(Request $request, Site $site)
    {
        [$f, , $common] = $this->setup($request, $site, 'accessibility', options: false);
        $ch = ClickHouse::make();
        $latest = Scans::latest($site);
        if ($latest?->status === 'running') {
            Scans::refresh($latest, $ch);
        }
        $running = $latest?->status === 'running' ? $latest : null;
        $task = $this->task($request, $site);
        $target = Registry::siteTarget($site);
        $admin = (bool) auth()->user()?->isAdmin();

        $report = null;
        if ($task) {
            $in = Scans::gradeInputs($task, $ch);
            $grades = Scans::grades($site, $in);
            $report = [
                'id' => $task->id, 'status' => $task->status, 'at' => $task->created_at->format('j M Y, H:i'), 'ago' => $task->created_at->diffForHumans(),
                'by' => $task->creator?->name ?? (($task->spec['trigger'] ?? '') === 'weekly' ? 'Weekly schedule' : null),
                'pages' => $in['pages'], 'types' => $in['types'], 'errors' => $in['errors'], 'scans' => $in['scans'], 'expected' => $task->expected, 'axe' => $in['axe'],
                'grades' => $grades['wcag'], 'laws' => $grades['laws'],
                'issues' => Scans::issues($task, $ch),
                'fixed' => Scans::fixed($task, $ch),
                'pageRows' => Scans::pageRows($task, $ch),
                'compared' => (bool) Scans::earlier($task, 1),
                'csvUrl' => route('site.a11y.csv', [$site, 'scan' => $task->id], false),
                'elementsUrl' => route('site.a11y.elements', [$site, 'scan' => $task->id], false),
            ];
        }

        $scans = LabTask::where('site_id', $site->id)->where('kind', 'a11y')->with('creator:id,name')->latest()->limit(20)->get()
            ->map(fn ($t) => ['id' => $t->id, 'status' => $t->status, 'at' => $t->created_at->format('j M Y, H:i'), 'pages' => $t->spec['pages'] ?? null,
                'href' => route('site.a11y', [$site, 'scan' => $t->id], false)])->values();

        return Inertia::render('Accessibility', $this->shell($f, $common) + [
            'report' => $report,
            'running' => $running ? ['id' => $running->id, 'done' => Scans::done($running, $ch), 'expected' => $running->expected,
                'ago' => $running->created_at->diffForHumans()] : null,
            'scans' => $scans,
            'history' => $task ? Scans::history($site, $target, $ch) : [],
            'target' => $target,
            'targets' => collect(Registry::targets())->map(fn ($t, $k) => ['key' => $k, 'label' => $t['label']])->values(),
            'siteLaws' => Registry::siteLaws($site),
            'allLaws' => collect(Registry::laws())->map(fn ($l) => ['id' => $l['id'], 'short' => $l['short'], 'name' => $l['name'], 'jurisdiction' => $l['jurisdiction']])->values(),
            'setup' => [
                'urls' => count($site->a11y_urls ?? []),
                'urlSample' => array_slice($site->a11y_urls ?? [], 0, 20),
                'sample' => (int) $site->a11y_sample,
                'sampleChoices' => Scans::SAMPLE_CHOICES,
                'weekly' => (bool) $site->a11y_weekly,
                'maxPages' => Scans::MAX_PAGES,
                'maxUrls' => UrlImport::MAX_URLS,
                'origin' => $site->origin,
            ],
            'urls' => [
                'scan' => auth()->check() ? route('a11y.scan', $site, false) : null,
                'import' => $admin ? route('a11y.import', $site, false) : null,
                'clear' => $admin ? route('a11y.urls.clear', $site, false) : null,
                'settings' => $admin ? route('a11y.settings', $site, false) : null,
                'preview' => auth()->check() ? route('a11y.preview', $site, false) : null,
            ],
        ]);
    }

    /** The pages the next scan would cover, so people know before they start one. */
    public function preview(Site $site)
    {
        $pages = Scans::pages($site);

        return response()->json(['pages' => count($pages), 'types' => count(array_unique(array_column($pages, 'page_type'))),
            'bySource' => array_count_values(array_column($pages, 'source')), 'sample' => array_slice($pages, 0, 50)]);
    }

    public function scan(Request $request, Site $site)
    {
        $running = Scans::latest($site);
        if ($running && Scans::refresh($running)->status === 'running') {
            return back()->with('status', 'A scan is already running.');
        }
        $task = Scans::queue($site, $request->user());
        if (! $task) {
            throw ValidationException::withMessages(['scan' => 'There are no pages to scan yet. Import a sitemap or a list of URLs, or add lab test pages.']);
        }
        Audit::record('a11y.scan_started', $site, ['pages' => $task->spec['pages']]);
        $minutes = max(1, (int) ceil($task->expected * 8 / 60));

        return redirect()->route('site.a11y', $site)->with('status', "Scan queued: {$task->spec['pages']} pages at desktop and mobile, roughly $minutes minutes once the lab worker reaches it.");
    }

    /** Pages to scan from a sitemap URL, an uploaded file (sitemap XML, CSV or text), or pasted text. */
    public function import(Request $request, Site $site)
    {
        $data = $request->validate([
            'sitemap_url' => ['nullable', 'url:http,https', 'max:2000'],
            'file' => ['nullable', 'file', 'max:20480', 'mimes:xml,csv,txt,gz', 'mimetypes:text/xml,application/xml,text/csv,text/plain,application/csv,application/gzip,application/x-gzip,application/octet-stream'],
            'text' => ['nullable', 'string', 'max:2000000'],
            'mode' => ['required', Rule::in(['replace', 'add'])],
        ]);
        $notes = [];
        if (! empty($data['sitemap_url'])) {
            $got = UrlImport::fetchSitemap($site, $data['sitemap_url']);
            $urls = $got['urls'];
            $notes = $got['errors'];
            $from = 'sitemap';
        } elseif ($request->hasFile('file')) {
            $urls = UrlImport::parse((string) file_get_contents($request->file('file')->getRealPath()));
            $from = 'file';
        } elseif (trim((string) ($data['text'] ?? '')) !== '') {
            $urls = UrlImport::parse((string) $data['text']);
            $from = 'text';
        } else {
            throw ValidationException::withMessages(['text' => 'Give a sitemap address, a file, or a list of URLs.']);
        }
        $clean = UrlImport::clean($site, $data['mode'] === 'add' ? [...($site->a11y_urls ?? []), ...$urls] : $urls);
        if (! $clean['urls'] && $urls) {
            throw ValidationException::withMessages(['text' => "None of those URLs are on {$site->origin} or a staging host, so none were kept."]);
        }
        $site->forceFill(['a11y_urls' => $clean['urls']])->save();
        Audit::record('a11y.urls_imported', $site, ['from' => $from, 'mode' => $data['mode'], 'kept' => count($clean['urls']), 'dropped' => $clean['dropped']]);
        $msg = (count($clean['urls']) === 1 ? '1 imported page' : count($clean['urls']).' imported pages').' to scan.'.($clean['dropped'] ? " {$clean['dropped']} skipped (another host, not a web address, or over the limit)." : '');

        return back()->with('status', trim($msg.' '.implode(' ', array_slice($notes, 0, 3))));
    }

    public function clearUrls(Site $site)
    {
        $n = count($site->a11y_urls ?? []);
        $site->forceFill(['a11y_urls' => null])->save();
        Audit::record('a11y.urls_cleared', $site, ['removed' => $n]);

        return back()->with('status', 'Imported pages removed.');
    }

    public function settings(Request $request, Site $site)
    {
        $data = $request->validate([
            'target' => ['required', Rule::in(array_keys(Registry::targets()))],
            'laws' => ['array'],
            'laws.*' => [Rule::in(array_column(Registry::laws(), 'id'))],
            'sample' => ['required', 'integer', Rule::in(Scans::SAMPLE_CHOICES)],
            'weekly' => ['boolean'],
        ]);
        $before = ['target' => Registry::siteTarget($site), 'laws' => Registry::siteLaws($site), 'sample' => (int) $site->a11y_sample, 'weekly' => (bool) $site->a11y_weekly];
        $after = ['target' => $data['target'], 'laws' => array_values(array_unique($data['laws'] ?? [])), 'sample' => (int) $data['sample'], 'weekly' => (bool) ($data['weekly'] ?? false)];
        $site->forceFill(['a11y_target' => $after['target'], 'a11y_laws' => $after['laws'] ?: null, 'a11y_sample' => $after['sample'], 'a11y_weekly' => $after['weekly']])->save();
        $changes = array_filter($after, fn ($v, $k) => $before[$k] !== $v, ARRAY_FILTER_USE_BOTH);
        $changes && Audit::record('a11y.settings', $site, $changes);

        return back()->with('status', 'Accessibility settings saved.');
    }

    /** Every element of one issue, for expanding a row in the list. */
    public function elements(Request $request, Site $site)
    {
        $task = $this->task($request, $site) ?? abort(404);
        $fp = (string) $request->query('fingerprint', '');
        abort_unless(preg_match('/^[a-f0-9]{16,64}$/', $fp), 422);

        return response()->json(['elements' => Scans::elements($task, ClickHouse::make(), $fp, 500)]);
    }

    /** The elements to fix, one row per element, for a spreadsheet or a ticket tracker. */
    public function csv(Request $request, Site $site): StreamedResponse
    {
        $task = $this->task($request, $site) ?? abort(404);
        $ch = ClickHouse::make();
        $issues = collect(Scans::issues($task, $ch))->keyBy('fingerprint');
        $lawsBy = Registry::lawsByCriterion(Registry::siteLaws($site), now()->toDateString());
        $lines = array_map(fn ($r) => [
            $r['kind'] === 'fail' ? 'Fails' : 'Needs a check', $r['impact'], $r['help'], implode(' ', $r['criteria']),
            implode(', ', array_unique(array_merge(...array_map(fn ($c) => $lawsBy[$c] ?? [], $r['criteria'] ?: [''])))),
            $r['url'], $r['page_type'], $r['device'], $r['selector'], $r['html'], $r['summary'], $r['rule'], $r['help_url'],
            $issues[$r['fingerprint']]['change'] ?? '', $r['fingerprint'],
        ], Scans::elements($task, $ch, null, 50000));

        return ExportController::csv(Str::slug($site->name).'-accessibility-'.$task->created_at->format('Y-m-d').'.csv',
            ['Result', 'Impact', 'Issue', 'WCAG criteria', 'Laws', 'URL', 'Page type', 'Viewport', 'Element (CSS selector)', 'HTML', 'What to fix', 'Rule', 'How to fix', 'Since last scan', 'Issue id'],
            $lines);
    }
}
