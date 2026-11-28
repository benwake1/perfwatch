<?php

namespace App\Http\Controllers;

use App\Models\Site;
use Illuminate\Http\Request;

/**
 * Serves rum.js with the site's settings in front of it:
 *
 *   (window.__perfwatchSites=window.__perfwatchSites||{})["key"]={"sample":1,"conv":1,...};
 *
 * so the snippet only needs the key and never changes when the settings do.
 * Browsers and CDNs may keep it for five minutes, so a change reaches visitors
 * within about that. An unknown key gets the script alone, which sends nothing
 * the beacon endpoint would keep.
 */
class RumScriptController extends Controller
{
    public const MAX_AGE = 300;

    public function __invoke(Request $request)
    {
        $bundle = self::bundle();
        if ($bundle === null) {
            abort(404);
        }

        $key = (string) $request->query('key', '');
        $site = preg_match('/^[A-Za-z0-9_-]{1,64}$/', $key) ? Site::lookup($key) : null;
        $body = $site
            ? '(window.__perfwatchSites=window.__perfwatchSites||{})['.json_encode($key).']='.json_encode($site['rum'] ?? (object) []).";\n".$bundle
            : $bundle;

        $etag = '"'.md5($body).'"';
        $headers = [
            'Content-Type' => 'text/javascript; charset=utf-8',
            'Cache-Control' => 'public, max-age='.self::MAX_AGE.', stale-while-revalidate=3600',
            'ETag' => $etag,
            // Lets a page load it with crossorigin (for error details or SRI) too.
            'Access-Control-Allow-Origin' => '*',
        ];
        if (trim((string) $request->header('If-None-Match')) === $etag) {
            return response('', 304, $headers);
        }

        return response($body, 200, $headers);
    }

    /** The built script, read once per PHP process. */
    private static function bundle(): ?string
    {
        static $bundle;
        if ($bundle === null) {
            $path = config('perf.rum_script');
            $bundle = is_string($path) && is_file($path) ? (string) file_get_contents($path) : false;
        }

        return $bundle === false ? null : $bundle;
    }
}
