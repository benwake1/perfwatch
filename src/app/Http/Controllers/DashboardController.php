<?php

namespace App\Http\Controllers;

use App\Console\Commands\QueueLabTests;
use App\Http\Controllers\Concerns\SiteShell;
use App\Support\Crux;
use App\Support\Fmt;
use App\Models\Notice;
use App\Models\Site;
use App\Support\ClickHouse;
use App\Support\Psi;
use App\Support\Filters;
use App\Support\Insights;
use App\Support\Metrics;
use App\Support\LabBudgets;
use App\Support\Notices;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Throwable;

/** The per-site dashboard: overview, one page per metric, pages, third parties, lab, CrUX, install. */
class DashboardController extends Controller
{
    use SiteShell;

    public const METRIC_PAGES = ['lcp', 'inp', 'cls', 'fcp', 'ttfb'];

    public function index()
    {
        $sites = Site::orderBy('name')->get();
        if ($sites->count() === 1) {
            return redirect()->route('site', $sites->first());
        }

        $summaries = [];
        $error = null;
        try {
            $ch = ClickHouse::make();
            $f = new Filters;
            foreach ($sites as $site) {
                $summaries[$site->id] = (new Metrics($ch, $site, $f))->summary();
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }

        $notices = Notices::counts();

        return Inertia::render('Sites', [
            'sites' => $sites->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'origin' => $s->origin,
                'href' => route('site', $s, false), 'summary' => $summaries[$s->id] ?? null, 'notices' => $notices[$s->id] ?? 0])->values(),
            'error' => $error,
            'createUrl' => auth()->user()->isAdmin() ? route('site.create', [], false) : null,
            'thresholds' => config('perf.thresholds'),
        ]);
    }

    public function overview(Request $request, Site $site)
    {
        [$f, $m, $common] = $this->setup($request, $site, 'overview');
        $summary = $m->summary();
        $previous = $m->previousSummary();
        $targets = $m->targetStatus($site->targetList());

        return Inertia::render('Overview', $this->shell($f, $common) + [
            'targets' => $targets,
            'summary' => $summary,
            'previous' => $previous,
            'trend' => $m->trend(),
            'previousTrend' => $m->previousTrend(),
            'heatmap' => $m->heatmap(),
            'pageTypes' => $m->pageTypes(),
            'insights' => Insights::build($summary, $previous, $m->pageTypes(30), $m->scriptHosts(5), $f, $m->cacheSplit(), $targets),
            'notices' => auth()->check()
                ? Notice::open()->where('site_id', $site->id)->orderByRaw("CASE level WHEN 'poor' THEN 0 ELSE 1 END")->orderByDesc('first_seen_at')
                    ->limit(20)->get()->map(fn (Notice $n) => $n->props($site))->values()
                : [],
        ]);
    }

    public function metric(Request $request, Site $site, string $metric)
    {
        abort_unless(in_array($metric, self::METRIC_PAGES, true), 404);
        [$f, $m, $common] = $this->setup($request, $site, $metric);

        $splits = [];
        $columns = ['template' => 'Page type', 'device' => 'Device', 'browser' => 'Browser', 'country' => 'Country', 'connection' => 'Connection', 'nav_type' => 'Navigation'];
        if ($metric === 'inp') {
            $columns += ['inp_type' => 'Interaction type', 'inp_load_state' => 'Page state when interacting'];
        }
        $columns['cacheable'] = 'Full-page cache';
        foreach ($columns as $column => $label) {
            $rows = $m->byColumn($metric, $column, 10);
            $splits[$column] = ['label' => $label, 'key' => Filters::keyFor($column), 'rows' => $rows,
                'sparks' => $rows ? (object) $m->byColumnTrend($metric, $column, array_column($rows, 'value')) : (object) []];
        }
        // Only sites that send <meta name="page-cacheable"> (e.g. Magento with the PerfWatch module) get this split.
        if (! array_filter($splits['cacheable']['rows'], fn ($r) => $r['value'] !== '(not set)')) {
            unset($splits['cacheable']);
        }

        $data = match ($metric) {
            'lcp' => ['parts' => $m->lcpParts(), 'partsTrend' => $m->lcpPartsTrend(), 'elements' => $m->lcpElements(), 'resources' => $m->lcpResources()],
            'inp' => ['parts' => $m->inpPhases(), 'partsTrend' => $m->inpPhasesTrend(), 'elements' => $m->inpElements(), 'scripts' => $m->scriptHosts(10)],
            'cls' => ['elements' => $m->clsElements()],
            default => [],
        };

        return Inertia::render('Metric', $this->shell($f, $common) + $data + [
            'metric' => $metric,
            'about' => Fmt::ABOUT[$metric],
            'summary' => $m->summary(),
            'previous' => $m->previousSummary(),
            'trend' => $m->trend(),
            'previousTrend' => $m->previousTrend(),
            'histogram' => $m->histogram($metric),
            'splits' => array_values($splits),
        ]);
    }

    public function pages(Request $request, Site $site)
    {
        [$f, $m, $common] = $this->setup($request, $site, 'pages');

        $pages = $m->pages();
        $slower = [];
        if (auth()->check()) {
            foreach (Notice::open()->where('site_id', $site->id)->where('kind', 'page_slower')->orderBy('first_seen_at')->get() as $n) {
                $slower[$n->data['path'] ?? ''][] = ['metric' => $n->data['metric'] ?? null, 'title' => $n->title, 'since' => $n->first_seen_at->diffForHumans()];
            }
        }

        return Inertia::render('Pages', $this->shell($f, $common) + [
            'pages' => $pages,
            'previous' => (object) $m->pagesPrevious(array_slice(array_column($pages, 'path'), 0, 200)),
            'slower' => (object) $slower,
        ]);
    }

    public function thirdParties(Request $request, Site $site)
    {
        [$f, $m, $common] = $this->setup($request, $site, 'third');

        return Inertia::render('ThirdParties', $this->shell($f, $common) + ['scripts' => $m->scriptHosts(50)]);
    }

    /** How often pages come from the CDN or the server's page cache, and what a miss costs. */
    public function cache(Request $request, Site $site)
    {
        [$f, $m, $common] = $this->setup($request, $site, 'cache');

        return Inertia::render('Cache', $this->shell($f, $common) + [
            'summary' => $m->cacheSummary(),
            'trend' => $m->cacheTrend(),
            'types' => $m->cacheByType(),
            'misses' => $m->cacheMisses(),
        ]);
    }

    /** Conversion rate against how fast the landing page was. */
    public function conversions(Request $request, Site $site)
    {
        [$f, $m, $common] = $this->setup($request, $site, 'conversions');
        $summary = $m->conversionSummary();
        $has = $summary['sessions'] > 0;

        return Inertia::render('Conversions', $this->shell($f, $common) + [
            'enabled' => (bool) $site->conversions_enabled,
            'summary' => $summary,
            'byRating' => $has ? (object) $m->conversionByRating() : (object) [],
            'buckets' => $has ? collect(['lcp', 'inp', 'cls', 'ttfb'])->mapWithKeys(fn ($x) => [$x => $m->conversionBuckets($x)]) : (object) [],
            'types' => $has ? $m->conversionByType() : [],
            'settingsUrl' => auth()->user()?->isAdmin() ? route('site.settings', $site, false) : null,
        ]);
    }

    /** JavaScript errors, failed requests and browser reports from real visitors, grouped. */
    public function errors(Request $request, Site $site)
    {
        [$f, $m, $common] = $this->setup($request, $site, 'errors');
        $groups = $m->errorGroups('', 150);
        $latest = $common['deploys']->where('kind', '!=', 'note')->last();
        $since = $latest ? $latest->deployed_at->getTimestamp() : null;

        return Inertia::render('Errors', $this->shell($f, $common) + [
            'summary' => $m->errorSummary(),
            'trend' => $m->errorTrend(),
            'groups' => array_map(fn ($g) => $g + ['new' => $since !== null && $g['first_ts'] !== null && $g['first_ts'] >= $since], $groups),
            'latestRelease' => $latest ? ['release' => $latest->release, 't' => $latest->deployed_at->utc()->format('Y-m-d H:i')] : null,
            'fonts' => $m->fontTimings(),
            'consoleEnabled' => (bool) $site->capture_console,
            'settingsUrl' => auth()->user()?->isAdmin() ? route('site.settings', $site, false) : null,
        ]);
    }

    public function lab(Request $request, Site $site)
    {
        [$f, $m, $common] = $this->setup($request, $site, 'lab', options: false);
        $mins = $site->lab_interval_minutes;
        $budgets = LabBudgets::list($site);

        return Inertia::render('Lab', $this->shell($f, $common) + [
            'lab' => array_map(fn ($r) => $r + [
                'debugUrl' => ($r['run_id'] ?? '') !== '' ? route('site.lab.debug', [$site, $r['run_id']], false) : null,
                'budgets' => ($r['runs_total'] ?? 0) && ($r['error'] ?? '') === '' ? LabBudgets::check($budgets, $r, $r['path'] ?: '/', $r['device']) : [],
            ], $m->labVsField()),
            'scores' => (object) $m->labScores(90),
            'weights' => (object) $m->labWeights(90),
            // Releases over the whole history shown, not just the dashboard range.
            'labDeploys' => $site->deploys()->where('deployed_at', '>=', now()->subDays(90))->orderBy('deployed_at')->get(['release', 'kind', 'deployed_at'])
                ->map(fn ($d) => ['t' => $d->deployed_at->utc()->format('Y-m-d H:i'), 'release' => $d->release, 'kind' => $d->kind]),
            'interval' => $mins >= 60 ? ($mins / 60).' hours' : $mins.' minutes',
            'psiEnabled' => (bool) $site->psi_enabled,
            'runUrl' => auth()->check() ? route('site.lab.run', $site, false) : null,
        ]);
    }

    /** One lab run's timeline: filmstrip, screenshot, waterfall, fonts and console. */
    public function labRun(Request $request, Site $site, string $run)
    {
        [$f, $m, $common] = $this->setup($request, $site, 'lab', options: false);
        $r = $m->labRun($run) ?? abort(404);

        return Inertia::render('LabRun', $this->shell($f, $common) + [
            'run' => $r,
            'others' => array_map(fn ($o) => $o + ['href' => route('site.lab.debug', [$site, $o['run_id']], false)],
                $m->labRunsWithTimeline($r['url'], $r['device'])),
            'reportUrl' => $r['has_report'] ? route('site.lab.report', [$site, $run], false) : null,
            'currentUrl' => route('site.lab.debug', [$site, $run], false),
        ]);
    }

    /** The full Lighthouse report for a run, to open in Lighthouse's own viewer. */
    public function labReport(Site $site, string $run)
    {
        $m = new Metrics(ClickHouse::make(), $site, new Filters);
        $json = $m->labReport($run) ?? abort(404);
        $meta = $m->labRun($run);
        $name = 'lighthouse-'.trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(($meta['path'] ?? 'page').'-'.($meta['device'] ?? ''))), '-')
            .'-'.str_replace([' ', ':'], ['-', ''], $meta['run_at'] ?? 'run').'.json';

        return response($json, 200, [
            'Content-Type' => 'application/json',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
        ]);
    }

    public function crux(Request $request, Site $site)
    {
        [$f, $m, $common] = $this->setup($request, $site, 'crux', options: false);
        $device = ($f->active['device'] ?? 'mobile') === 'desktop' ? 'desktop' : 'mobile';
        $crux = $m->cruxLatest();
        $source = Crux::sourceFor($site);
        $last = $source && ! $crux ? Crux::lastPull($site->id) : null;

        return Inertia::render('Crux', $this->shell($f, $common) + [
            'crux' => $crux,
            'history' => $m->cruxHistory($device),
            'device' => $device,
            'origin' => $site->origin,
            'hasKey' => (bool) $source,
            'lastPull' => $last ? $last + ['ago' => \Illuminate\Support\Carbon::parse($last['at'])->diffForHumans()] : null,
            'pullUrl' => $source && auth()->user()?->isAdmin() ? route('settings.crux.pull', [], false) : null,
        ]);
    }

    public function install(Request $request, Site $site)
    {
        [$f, $m, $common] = $this->setup($request, $site, 'install', options: false);
        $base = rtrim(config('app.url'), '/');
        $status = $m->installStatus();

        return Inertia::render('Install', $this->shell($f, $common) + [
            'status' => $status + ['ago' => ! empty($status['last_seen']) && ($status['views_24h'] ?? 0)
                ? \Illuminate\Support\Carbon::parse($status['last_seen'], 'UTC')->diffForHumans() : null],
            'statusUrl' => route('site.install.status', $site, false),
            'snippet' => $site->snippet($base),
            'src' => $base.'/rum.js?key='.$site->public_key,
            'base' => $base,
            'host' => $site->host(),
            'appHost' => parse_url($base, PHP_URL_HOST),
            'samplePct' => round($site->sample_rate * 100),
            // The deploy token is a secret: only admins see the pipeline command.
            'deployToken' => $request->user()->isAdmin() ? $site->deploy_token : null,
        ]);
    }

    /** Polled by the install page to show "receiving data". */
    public function installStatus(Site $site)
    {
        return response()->json((new Metrics(ClickHouse::make(), $site, new Filters))->installStatus());
    }

    public function runLab(Site $site)
    {
        $count = QueueLabTests::queue($site);
        if ($site->psi_enabled) {
            Psi::requestRun($site->id);
        }

        return back()->with('status', "Queued $count lab tests".($site->psi_enabled ? ' and Google PageSpeed Insights' : '').'. Results appear here in a few minutes.');
    }

}
