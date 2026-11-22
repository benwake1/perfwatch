<?php

namespace App\Http\Controllers;

use App\Support\Audit;
use App\Models\Site;
use App\Support\StatusPage;
use Illuminate\Http\Request;

/** The opt-in public status page: no sign-in, one site, uptime numbers only. */
class StatusPageController extends Controller
{
    public function show(string $slug)
    {
        $site = StatusPage::find($slug);
        abort_unless($site, 404);
        $data = StatusPage::data($site);

        return response()->view('status-page', ['s' => $data])
            ->header('Cache-Control', 'private, max-age='.StatusPage::CACHE_SECONDS)
            ->header('X-Robots-Tag', $data['indexable'] ? 'all' : 'noindex, nofollow');
    }

    public function json(string $slug)
    {
        $site = StatusPage::find($slug);
        abort_unless($site, 404);

        return response()->json(StatusPage::data($site))
            ->header('Cache-Control', 'private, max-age='.StatusPage::CACHE_SECONDS)
            ->header('Access-Control-Allow-Origin', '*')
            ->header('X-Robots-Tag', 'noindex');
    }

    /** Admin: switch the page on or off and set what it shows. */
    public function update(Request $request, Site $site)
    {
        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:100'],
        ]);
        $site->status_page_enabled = $request->boolean('enabled');
        $site->status_page_title = trim((string) ($data['title'] ?? '')) ?: null;
        $site->status_page_response_times = $request->boolean('response_times');
        $site->status_page_indexable = $request->boolean('indexable');
        if ($site->status_page_enabled && ! $site->status_page_slug) {
            $site->status_page_slug = StatusPage::newSlug();
        }
        $site->save();
        StatusPage::forget($site);
        Audit::record('status_page.saved', $site, ['enabled' => $site->status_page_enabled, 'title' => $site->status_page_title, 'response_times' => $site->status_page_response_times, 'indexable' => $site->status_page_indexable]);

        return back()->with('status', $site->status_page_enabled ? 'Status page saved. It is public.' : 'Status page is off. Its address now shows “not found”.');
    }

    /** Admin: a new address; the old one stops working at once. */
    public function regenerate(Site $site)
    {
        $site->update(['status_page_slug' => StatusPage::newSlug()]);
        StatusPage::forget($site);
        Audit::record('status_page.regenerated', $site);

        return back()->with('status', 'New status page address created. The old one no longer works.');
    }
}
