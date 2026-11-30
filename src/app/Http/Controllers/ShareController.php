<?php

namespace App\Http\Controllers;

use App\Support\Audit;
use App\Models\ShareLink;
use App\Models\Site;
use Illuminate\Http\Request;

/** Read-only links to one site's dashboard for people without an account (clients, colleagues). */
class ShareController extends Controller
{
    public const SESSION = 'perf_share';

    /** Open a link: remember it in the session and go to the site's overview. */
    public function open(Request $request, string $token)
    {
        $link = ShareLink::findActive($token);
        abort_unless($link, 404, 'This link has expired or been turned off.');

        $link->forceFill(['last_used_at' => now()])->save();
        $request->session()->put(self::SESSION, $link->id);

        // ?to=/sites/{id}/accessibility (or /sites/{id}-name/...) opens a page of the shared site straight away (used by make a11y-self).
        $to = (string) $request->query('to', '');
        if (preg_match('#^/sites/'.$link->site_id.'(-[a-z0-9-]*)?(/[a-z0-9-]+)*$#', $to)) {
            return redirect($to);
        }

        return redirect()->route('site', $link->site);
    }

    public function store(Request $request, Site $site)
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:100'],
            'days' => ['required', 'integer', 'in:0,7,30,90,365'],
        ]);
        [$link, $token] = ShareLink::issue($site, $data['label'], $data['days'] ? now()->addDays((int) $data['days']) : null, $request->user());

        Audit::record('share.created', $link, ['label' => $data['label'], 'days' => (int) $data['days']]);

        return back()->with('share_url', route('share.open', $token))->with('status', "Share link for \"{$data['label']}\" created. Copy it now: it isn't shown again.");
    }

    public function destroy(Site $site, ShareLink $link)
    {
        abort_unless($link->site_id === $site->id, 404);
        Audit::record('share.revoked', $link, ['label' => $link->label]);
        $link->delete();

        return back()->with('status', "Share link \"{$link->label}\" turned off. Anyone using it loses access straight away.");
    }
}
