<?php

namespace App\Http\Controllers;

use App\Models\Deploy;
use App\Models\Site;
use App\Support\ClickHouse;
use App\Support\Filters;
use App\Support\Metrics;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Releases and notes: what changed, and how the numbers moved before and after. */
class ReleaseController extends Controller
{
    /** Markers in the last 90 days, newest first, each with 24 hours either side. */
    public function index(Request $request, Site $site)
    {
        $f = Filters::fromRequest($request);
        $m = new Metrics(ClickHouse::make(), $site, $f);

        $markers = $site->deploys()->with('user:id,name')->where('deployed_at', '>=', now()->subDays(90))->orderBy('deployed_at')->get();
        $rows = [];
        foreach ($markers as $i => $d) {
            if (count($markers) - $i > 25) {
                continue; // compare the latest 25; older ones still get listed
            }
            $rows[$d->id] = $m->markerCompare($d->deployed_at->getTimestamp(),
                $markers->get($i - 1)?->deployed_at?->getTimestamp(), $markers->get($i + 1)?->deployed_at?->getTimestamp());
        }

        return view('perf.releases', $this->common($site, $f, 'releases') + [
            'markers' => $markers->reverse()->values(),
            'compare' => $rows,
        ]);
    }

    /** One marker, broken down by page type. */
    public function show(Request $request, Site $site, Deploy $deploy)
    {
        abort_unless($deploy->site_id === $site->id, 404);
        $f = Filters::fromRequest($request);
        $m = new Metrics(ClickHouse::make(), $site, $f);
        $prev = $site->deploys()->where('deployed_at', '<', $deploy->deployed_at)->max('deployed_at');
        $next = $site->deploys()->where('deployed_at', '>', $deploy->deployed_at)->min('deployed_at');
        $ts = fn ($v) => $v ? Carbon::parse($v)->getTimestamp() : null;
        $at = $deploy->deployed_at->getTimestamp();

        return view('perf.release', $this->common($site, $f, 'releases') + [
            'deploy' => $deploy,
            'total' => $m->markerCompare($at, $ts($prev), $ts($next)),
            'types' => $m->markerCompare($at, $ts($prev), $ts($next), byType: true)['types'],
        ]);
    }

    public function storeNote(Request $request, Site $site)
    {
        $data = $request->validate([
            'release' => ['required', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:255'],
            'at' => ['nullable', 'date', 'before_or_equal:'.now()->addDay()->toDateTimeString()],
        ]);

        $site->deploys()->create([
            'kind' => 'note',
            'release' => $data['release'],
            'note' => $data['note'] ?? null,
            'deployed_at' => isset($data['at']) ? Carbon::parse($data['at'], 'UTC') : now(),
            'user_id' => $request->user()->id,
        ]);

        return back()->with('status', 'Note added. It shows on the time charts.');
    }

    /** Admins can remove any marker; others only notes they added. */
    public function destroy(Request $request, Site $site, Deploy $deploy)
    {
        abort_unless($deploy->site_id === $site->id, 404);
        $user = $request->user();
        abort_unless($user->isAdmin() || ($deploy->isNote() && $deploy->user_id === $user->id), 403);
        $deploy->delete();

        return back()->with('status', ($deploy->isNote() ? 'Note' : 'Release marker').' removed.');
    }

    private function common(Site $site, Filters $f, string $section): array
    {
        return [
            'site' => $site,
            'sites' => Site::orderBy('name')->get(['id', 'name']),
            'section' => $section,
            'f' => $f,
            'options' => [],
            'deploys' => collect(),
            'thresholds' => config('perf.thresholds'),
        ];
    }
}
