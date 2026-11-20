<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SiteShell;
use App\Models\Deploy;
use App\Models\Site;
use App\Support\Filters;
use App\Support\Metrics;
use App\Support\ReleaseReview;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;

/** Releases and notes: what changed, how the numbers moved, and who has reviewed it. */
class ReleaseController extends Controller
{
    use SiteShell;

    /** How many of the newest markers get a verdict on the list; older ones are worked out when opened. */
    private const REVIEWED_ON_LIST = 25;

    /** Markers in the last 90 days, newest first, each with a verdict on the week either side. */
    public function index(Request $request, Site $site)
    {
        [$f, $m, $common] = $this->setup($request, $site, 'releases', options: false);
        $user = $request->user();

        $markers = $site->deploys()->with(['user:id,name', 'reviewer:id,name'])->where('deployed_at', '>=', now()->subDays(90))->orderBy('deployed_at')->get();
        $rows = [];
        foreach ($markers as $i => $d) {
            $review = null;
            if (count($markers) - $i <= self::REVIEWED_ON_LIST) {
                $review = $this->verdictFor($m, $f, $d, $markers->get($i - 1)?->deployed_at?->getTimestamp(), $markers->get($i + 1)?->deployed_at?->getTimestamp());
                unset($review['types']);
            }
            $rows[] = $this->row($site, $f, $d, $user) + ['review' => $review];
        }

        return Inertia::render('Releases', $this->shell($f, $common) + [
            'markers' => array_reverse($rows),
            'noteUrl' => $user ? route('note.store', $site, false) : null,
            'now' => now()->utc()->format('Y-m-d\TH:i'),
            'reviewHours' => ReleaseReview::HOURS,
            'minSamples' => ReleaseReview::MIN_SAMPLES,
        ]);
    }

    /** One marker: the verdict per metric and per page type, and its review. */
    public function show(Request $request, Site $site, Deploy $deploy)
    {
        abort_unless($deploy->site_id === $site->id, 404);
        [$f, $m, $common] = $this->setup($request, $site, 'releases', options: false);
        $deploy->load(['user:id,name', 'reviewer:id,name']);
        $ts = fn ($v) => $v ? Carbon::parse($v)->getTimestamp() : null;
        $prev = $ts($site->deploys()->where('deployed_at', '<', $deploy->deployed_at)->max('deployed_at'));
        $next = $ts($site->deploys()->where('deployed_at', '>', $deploy->deployed_at)->min('deployed_at'));
        $review = $this->verdictFor($m, $f, $deploy, $prev, $next);

        $w = $review['window'];
        $span = ['from' => gmdate('Y-m-d\TH:i', $w['start'] - $w['start'] % 3600), 'to' => gmdate('Y-m-d\TH:i', (int) ceil(max($w['end'], $w['at'] + 3600) / 3600) * 3600)];
        $types = [];
        foreach ($review['types'] as $type => $sides) {
            $types[] = ['type' => $type, 'before' => $sides['before'] ?? ['views' => 0], 'after' => $sides['after'] ?? ['views' => 0],
                'verdicts' => ReleaseReview::metrics($sides['before'] ?? [], $sides['after'] ?? [], ['lcp', 'inp', 'cls'], type: true),
                'href' => route('site', $site, false).'?'.http_build_query($span + ['type' => $type])];
        }
        unset($review['types']);

        return Inertia::render('Release', $this->shell($f, $common) + [
            'deploy' => $this->row($site, $f, $deploy, $request->user()),
            'review' => $review,
            'types' => $types,
            'spanUrl' => route('site', $site, false).'?'.http_build_query($span),
            'minSamples' => ReleaseReview::MIN_SAMPLES,
        ]);
    }

    /** Sign a marker off, with an optional note ("checked, LCP dip is the hero image, fix in 2.4"). */
    public function review(Request $request, Site $site, Deploy $deploy)
    {
        abort_unless($deploy->site_id === $site->id, 404);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:255']]);
        $deploy->update(['reviewed_at' => now(), 'reviewed_by' => $request->user()->id, 'review_note' => $data['note'] ?? null]);

        return back()->with('status', "Marked “{$deploy->release}” as reviewed.");
    }

    public function reopen(Site $site, Deploy $deploy)
    {
        abort_unless($deploy->site_id === $site->id, 404);
        $deploy->update(['reviewed_at' => null, 'reviewed_by' => null, 'review_note' => null]);

        return back()->with('status', "“{$deploy->release}” is back in the review queue.");
    }

    /** The marker fields both pages show. */
    private function row(Site $site, Filters $f, Deploy $d, $user): array
    {
        return [
            'id' => $d->id,
            'at' => $d->deployed_at->utc()->format('j M Y H:i'),
            'kind' => $d->kind,
            'release' => $d->release,
            'note' => $d->note,
            'user' => $d->user?->name,
            'reviewed' => $d->reviewed_at ? ['at' => $d->reviewed_at->utc()->format('j M Y'), 'by' => $d->reviewer?->name, 'note' => $d->review_note] : null,
            'href' => $f->url('site.release', [$site, $d]),
            'reviewUrl' => $user ? route('release.review', [$site, $d], false) : null,
            'destroyUrl' => $user && ($user->isAdmin() || ($d->isNote() && $d->user_id === $user->id)) ? route('release.destroy', [$site, $d], false) : null,
        ];
    }

    /**
     * The week before against the week after (bounded by the markers either
     * side), with verdicts. Cached briefly while data is still arriving and
     * for a day once the window has closed.
     */
    private function verdictFor(Metrics $m, Filters $f, Deploy $d, ?int $prev, ?int $next): array
    {
        $at = $d->deployed_at->getTimestamp();
        $closed = $next !== null || time() - $at >= ReleaseReview::HOURS * 3600;
        $key = 'perf:review:'.$d->id.':'.md5(json_encode([$at, $prev, $next, $f->active, ReleaseReview::HOURS, ReleaseReview::Z, ReleaseReview::TYPE_Z, 'errors-v1']));

        return Cache::remember($key, $closed ? 86400 : 600, function () use ($m, $at, $prev, $next, $closed) {
            $total = $m->markerCompare($at, $prev, $next, ReleaseReview::HOURS);
            $types = $m->markerCompare($at, $prev, $next, ReleaseReview::HOURS, byType: true)['types'];
            $metrics = ReleaseReview::metrics($total['before'], $total['after']);
            $flags = ReleaseReview::typeFlags($types);

            return [
                'verdict' => ReleaseReview::overall($metrics, $flags),
                'metrics' => $metrics,
                'flags' => $flags,
                'before' => $total['before'],
                'after' => $total['after'],
                'window' => $total['window'],
                'closed' => $closed,
                'types' => $types,
                // Shown alongside the verdict, not part of it.
                'errors' => $m->markerErrors($total['window']['start'], $at, $total['window']['end']),
            ];
        });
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
