<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SiteShell;
use App\Support\A11y\Scans;
use App\Support\Audit;
use App\Support\ClickHouse;
use App\Models\Deploy;
use App\Models\Site;
use App\Support\Filters;
use App\Support\Metrics;
use App\Support\ReleaseReview;
use App\Support\ReleaseReviews;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;

/** Releases and notes: what changed, how the numbers moved, and who has reviewed it. */
class ReleaseController extends Controller
{
    use SiteShell;

    /** Markers in the last 90 days, newest first, each with a verdict on the week either side. */
    public function index(Request $request, Site $site)
    {
        [$f, $m, $common] = $this->setup($request, $site, 'releases', options: false);
        $user = $request->user();

        $rows = [];
        foreach (ReleaseReviews::list($site, $m, $f) as $item) {
            $rows[] = $this->row($site, $f, $item['deploy'], $user) + ['review' => $item['review']];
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
        $detail = ReleaseReviews::detail($site, $m, $f, $deploy);
        $span = $detail['span'];
        $review = $detail['review'];
        $types = array_map(fn ($t) => $t + ['href' => route('site', $site, false).'?'.http_build_query($span + ['type' => $t['type']])], $detail['types']);

        return Inertia::render('Release', $this->shell($f, $common) + [
            'deploy' => $this->row($site, $f, $deploy, $request->user()),
            'review' => $review,
            'types' => $types,
            'spanUrl' => route('site', $site, false).'?'.http_build_query($span),
            'minSamples' => ReleaseReview::MIN_SAMPLES,
            'a11y' => rescue(fn () => Scans::forRelease($site, $deploy, ClickHouse::make()), null),
        ]);
    }

    /** Sign a marker off, with an optional note ("checked, LCP dip is the hero image, fix in 2.4"). */
    public function review(Request $request, Site $site, Deploy $deploy)
    {
        abort_unless($deploy->site_id === $site->id, 404);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:255']]);
        $deploy->update(['reviewed_at' => now(), 'reviewed_by' => $request->user()->id, 'review_note' => $data['note'] ?? null]);
        Audit::record('release.reviewed', $deploy, ['release' => $deploy->release, 'note' => $data['note'] ?? null]);

        return back()->with('status', "Marked “{$deploy->release}” as reviewed.");
    }

    public function reopen(Site $site, Deploy $deploy)
    {
        abort_unless($deploy->site_id === $site->id, 404);
        $deploy->update(['reviewed_at' => null, 'reviewed_by' => null, 'review_note' => null]);
        Audit::record('release.reopened', $deploy, ['release' => $deploy->release]);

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
        Audit::record('deploy.deleted', $deploy, ['release' => $deploy->release, 'kind' => $deploy->kind]);
        $deploy->delete();

        return back()->with('status', ($deploy->isNote() ? 'Note' : 'Release marker').' removed.');
    }
}
