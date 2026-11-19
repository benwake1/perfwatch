<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;

/** Props every React page gets: who's signed in, flash messages and errors. */
class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        $manifest = public_path('build/manifest.json');

        return is_file($manifest) ? md5_file($manifest) : null;
    }

    public function share(Request $request): array
    {
        // Closures: resolved when the page renders, after route middleware (the share-link check) has run.
        return array_merge(parent::share($request), [
            'auth' => fn () => ($u = $request->user()) ? ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'admin' => $u->isAdmin()] : null,
            'shareLink' => fn () => ($l = $request->attributes->get('share')) ? ['label' => $l->label, 'site' => $l->site_id] : null,
            'flash' => fn () => ['status' => $request->session()->get('status')],
            // App-wide pages, for the user menu and the pages outside a site.
            'nav' => fn () => $request->user() ? [
                'sites' => route('sites', [], false),
                'account' => route('account', [], false),
                'users' => route('users', [], false),
                'appSettings' => route('settings', [], false),
                'newSite' => route('site.create', [], false),
                'logout' => route('logout', [], false),
            ] : null,
        ]);
    }
}
