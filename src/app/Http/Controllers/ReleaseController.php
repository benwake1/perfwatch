<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SiteShell;
use App\Models\Deploy;
use App\Models\Site;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;

/** Releases and notes: what changed, and how the numbers moved before and after. */
class ReleaseController extends Controller
{
    use SiteShell;

    /** Markers in the last 90 days, newest first, each with 24 hours either side. */
    public function index(Request $request, Site $site)
    {
        [$f, $m, $common] = $this->setup($request, $site, 'releases', options: false);
        $user = $request->user();

        $markers = $site->deploys()->with('user:id,name')->where('deployed_at', '>=', now()->subDays(90))->orderBy('deployed_at')->get();
        $rows = [];
        foreach ($markers as $i => $d) {
            $compare = null;
            if (count($markers) - $i <= 25) { // compare the latest 25; older ones still get listed
                $compare = $m->markerCompare($d->deployed_at->getTimestamp(),
                    $markers->get($i - 1)?->deployed_at?->getTimestamp(), $markers->get($i + 1)?->deployed_at?->getTimestamp());
            }
            $rows[] = [
                'id' => $d->id,
                'at' => $d->deployed_at->utc()->format('j M Y H:i'),
                'kind' => $d->kind,
                'release' => $d->release,
                'note' => $d->note,
                'user' => $d->user?->name,
                'compare' => $compare,
                'href' => $f->url('site.release', [$site, $d]),
                'destroyUrl' => $user && ($user->isAdmin() || ($d->isNote() && $d->user_id === $user->id)) ? route('release.destroy', [$site, $d], false) : null,
            ];
        }

        return Inertia::render('Releases', $this->shell($f, $common) + [
            'markers' => array_reverse($rows),
            'noteUrl' => $user ? route('note.store', $site, false) : null,
            'now' => now()->utc()->format('Y-m-d\TH:i'),
        ]);
    }

    /** One marker, broken down by page type. */
    public function show(Request $request, Site $site, Deploy $deploy)
    {
        abort_unless($deploy->site_id === $site->id, 404);
        [$f, $m, $common] = $this->setup($request, $site, 'releases', options: false);
        $prev = $site->deploys()->where('deployed_at', '<', $deploy->deployed_at)->max('deployed_at');
        $next = $site->deploys()->where('deployed_at', '>', $deploy->deployed_at)->min('deployed_at');
        $ts = fn ($v) => $v ? Carbon::parse($v)->getTimestamp() : null;
        $at = $deploy->deployed_at->getTimestamp();
        $total = $m->markerCompare($at, $ts($prev), $ts($next));
        $w = $total['window'];
        $span = ['from' => gmdate('Y-m-d\TH:i', $w['start'] - $w['start'] % 3600), 'to' => gmdate('Y-m-d\TH:i', (int) ceil(max($w['end'], $w['at'] + 3600) / 3600) * 3600)];
        $types = [];
        foreach ($m->markerCompare($at, $ts($prev), $ts($next), byType: true)['types'] as $type => $sides) {
            $types[] = ['type' => $type, 'before' => $sides['before'] ?? ['views' => 0], 'after' => $sides['after'] ?? ['views' => 0],
                'href' => route('site', $site, false).'?'.http_build_query($span + ['type' => $type])];
        }

        return Inertia::render('Release', $this->shell($f, $common) + [
            'deploy' => ['release' => $deploy->release, 'note' => $deploy->note, 'kind' => $deploy->kind, 'at' => $deploy->deployed_at->utc()->format('j M Y H:i')],
            'total' => $total,
            'types' => $types,
            'spanUrl' => route('site', $site, false).'?'.http_build_query($span),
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
}
