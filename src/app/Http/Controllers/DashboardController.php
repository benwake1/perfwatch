<?php

namespace App\Http\Controllers;

use App\Console\Commands\QueueLabTests;
use App\Models\Site;
use App\Support\ClickHouse;
use App\Support\Psi;
use App\Support\Filters;
use App\Support\Insights;
use App\Support\Metrics;
use Illuminate\Http\Request;
use Throwable;

/** The per-site dashboard: overview, one page per metric, pages, third parties, lab, CrUX, install. */
class DashboardController extends Controller
{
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

        return view('perf.sites', compact('sites', 'summaries', 'error'));
    }

    public function overview(Request $request, Site $site)
    {
        [$f, $m, $common] = $this->setup($request, $site, 'overview');
        $summary = $m->summary();
        $previous = $m->previousSummary();
        $targets = $m->targetStatus($site->targetList());

        return view('perf.overview', $common + [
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
            $splits[$column] = ['label' => $label, 'rows' => $rows, 'sparks' => $rows ? $m->byColumnTrend($metric, $column, array_column($rows, 'value')) : []];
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

        return view('perf.metric', $common + $data + [
            'metric' => $metric,
            'summary' => $m->summary(),
            'previous' => $m->previousSummary(),
            'trend' => $m->trend(),
            'previousTrend' => $m->previousTrend(),
            'histogram' => $m->histogram($metric),
            'splits' => $splits,
        ]);
    }

    public function pages(Request $request, Site $site)
    {
        [, $m, $common] = $this->setup($request, $site, 'pages');

        return view('perf.pages', $common + ['pages' => $m->pages()]);
    }

    public function thirdParties(Request $request, Site $site)
    {
        [, $m, $common] = $this->setup($request, $site, 'third');

        return view('perf.third-parties', $common + ['scripts' => $m->scriptHosts(50), 'phases' => $m->inpPhases()]);
    }

    public function lab(Request $request, Site $site)
    {
        [, $m, $common] = $this->setup($request, $site, 'lab');

        return view('perf.lab', $common + [
            'lab' => $m->labVsField(),
            'scores' => $m->labScores(90),
            // Releases over the whole history shown, not just the dashboard range.
            'labDeploys' => $site->deploys()->where('deployed_at', '>=', now()->subDays(90))->orderBy('deployed_at')->get(['release', 'kind', 'deployed_at'])
                ->map(fn ($d) => ['t' => $d->deployed_at->utc()->format('Y-m-d H:i'), 'release' => $d->release, 'kind' => $d->kind]),
        ]);
    }

    public function crux(Request $request, Site $site)
    {
        [$f, $m, $common] = $this->setup($request, $site, 'crux');

        return view('perf.crux', $common + [
            'crux' => $m->cruxLatest(),
            'history' => $m->cruxHistory($f->active['device'] ?? 'mobile'),
        ]);
    }

    public function install(Request $request, Site $site)
    {
        [, $m, $common] = $this->setup($request, $site, 'install');

        return view('perf.install', $common + ['status' => $m->installStatus()]);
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

    /** Filters, query layer and the data every page in the shell needs. */
    private function setup(Request $request, Site $site, string $section): array
    {
        $f = Filters::fromRequest($request);
        $m = new Metrics(ClickHouse::make(), $site, $f);

        $deploys = $site->deploys()
            ->whereBetween('deployed_at', [now()->setTimestamp($f->start()), now()->setTimestamp($f->end())])
            ->orderBy('deployed_at')
            ->get(['id', 'release', 'note', 'kind', 'deployed_at']);

        return [$f, $m, [
            'site' => $site,
            'sites' => Site::orderBy('name')->get(['id', 'name']),
            'section' => $section,
            'f' => $f,
            'options' => $m->filterOptions(),
            'deploys' => $deploys,
            'thresholds' => config('perf.thresholds'),
        ]];
    }
}
