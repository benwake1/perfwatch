<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SiteShell;
use App\Models\Site;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** The help and glossary page: what every feature and term means. The words live in the React page. */
class HelpController extends Controller
{
    use SiteShell;

    public function show(Request $request, Site $site)
    {
        [$f, , $common] = $this->setup($request, $site, 'help', options: false);

        return Inertia::render('Help', $this->shell($f, $common) + [
            'thresholds' => config('perf.thresholds'),
        ]);
    }
}
