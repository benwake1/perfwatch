<?php

namespace App\Http\Middleware;

use App\Support\TwoFactor;
use Closure;
use Illuminate\Http\Request;

/**
 * When an admin has turned on "Require two-factor", people who sign in with a
 * password and haven't set it up go to their account page to do so first.
 * SSO sign-ins are exempt (the provider handles it), as are AI assistant tokens.
 */
class RequireTwoFactor
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        if ($user && TwoFactor::mustSetUp($user) && ! $request->routeIs('account', 'account.two-factor.*', 'logout')) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                abort(403, 'Set up two-factor on your account page first.');
            }

            return redirect()->route('account')->with('status', 'Your admin requires two-factor sign-in. Set it up below to carry on.');
        }

        return $next($request);
    }
}
