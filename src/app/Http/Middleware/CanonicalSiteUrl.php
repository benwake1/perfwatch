<?php

namespace App\Http\Middleware;

use App\Models\Site;
use Closure;
use Illuminate\Http\Request;

/**
 * A page opened at /sites/8/... (an old link, a bookmark) or under a site's
 * old name moves to its current URL, /sites/8-ostro-demo/..., so the address
 * bar names the site. Only page loads: form posts, JSON and downloads are
 * answered where they were asked.
 */
class CanonicalSiteUrl
{
    public function handle(Request $request, Closure $next)
    {
        $route = $request->route();
        $site = $route?->parameter('site');
        // Signed URLs (the PDF renderer's) are only valid at the path they were signed for.
        if (! $site instanceof Site || ! $request->isMethod('GET') || $request->has('signature')
            || ! ($request->header('X-Inertia') || str_contains((string) $request->header('Accept'), 'text/html'))) {
            return $next($request);
        }
        $given = (string) $route->originalParameter('site');
        $key = $site->getRouteKey();
        $path = $request->getPathInfo();
        $prefix = '/sites/'.$given;
        if ($given === $key || ! str_starts_with($path, $prefix.'/') && $path !== $prefix) {
            return $next($request);
        }
        $query = $request->getQueryString();

        return redirect($request->getSchemeAndHttpHost().$request->getBaseUrl().'/sites/'.$key.substr($path, strlen($prefix)).($query ? '?'.$query : ''));
    }
}
