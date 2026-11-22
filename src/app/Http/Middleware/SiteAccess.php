<?php

namespace App\Http\Middleware;

use App\Models\Site;
use Closure;
use Illuminate\Http\Request;

/**
 * A signed-in person limited to some sites gets a 404 for any other site's
 * pages, the same as a site that doesn't exist, so ids can't be probed.
 * Runs before route model binding (see bootstrap/app.php).
 */
class SiteAccess
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        $site = $request->route()?->parameter('site');
        if ($user instanceof \App\Models\User && $site !== null) {
            $id = $site instanceof Site ? $site->id : (ctype_digit((string) $site) ? (int) $site : null);
            abort_unless($id !== null && $user->canSee($id), 404);
        }

        return $next($request);
    }
}
