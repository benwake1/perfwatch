<?php

namespace App\Http\Controllers;

use App\Console\Commands\QueueLabTests;
use App\Http\Controllers\Concerns\SiteShell;
use App\Support\Crux;
use App\Support\Fmt;
use App\Models\Site;
use App\Support\ClickHouse;
use App\Support\Psi;
use App\Support\Filters;
use App\Support\Insights;
use App\Support\Metrics;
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

        return Inertia::render('Sites', [
            'sites' => $sites->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'origin' => $s->origin,
                'href' => route('site', $s, false), 'summary' => $summaries[$s->id] ?? null])->values(),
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

        return Inertia::render('Pages', $this->shell($f, $common) + ['pages' => $m->pages()]);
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

    public function lab(Request $request, Site $site)
    {
        [$f, $m, $common] = $this->setup($request, $site, 'lab', options: false);
        $mins = $site->lab_interval_minutes;

        return Inertia::render('Lab', $this->shell($f, $common) + [
            'lab' => $m->labVsField(),
            'scores' => (object) $m->labScores(90),
            // Releases over the whole history shown, not just the dashboard range.
            'labDeploys' => $site->deploys()->where('deployed_at', '>=', now()->subDays(90))->orderBy('deployed_at')->get(['release', 'kind', 'deployed_at'])
                ->map(fn ($d) => ['t' => $d->deployed_at->utc()->format('Y-m-d H:i'), 'release' => $d->release, 'kind' => $d->kind]),
            'interval' => $mins >= 60 ? ($mins / 60).' hours' : $mins.' minutes',
            'psiEnabled' => (bool) $site->psi_enabled,
            'runUrl' => auth()->check() ? route('site.lab.run', $site, false) : null,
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
