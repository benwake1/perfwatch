<?php

namespace App\Http\Controllers;

use App\Support\Audit;
use App\Models\User;
use App\Support\TwoFactor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;

/** The code step of a password sign-in, for people with two-factor on. */
class TwoFactorController extends Controller
{
    /** Session key holding who passed the password step. They are not signed in. */
    public const PENDING = 'two_factor_pending';

    /** How long they have to give a code after the password. */
    public const MINUTES = 10;

    /** Wrong codes per person in 15 minutes. */
    public const FAILS = 5;

    public function show(Request $request)
    {
        if (! $this->pending($request)) {
            return redirect()->route('login');
        }

        return Inertia::render('TwoFactorChallenge');
    }

    public function verify(Request $request)
    {
        $user = $this->pending($request);
        if (! $user) {
            return redirect()->route('login')->withErrors(['email' => 'That sign-in took too long. Enter your password again.']);
        }
        $data = $request->validate(['code' => ['required', 'string', 'max:40']]);

        $key = 'two-factor:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, self::FAILS)) {
            $request->session()->forget(self::PENDING);

            return redirect()->route('login')->withErrors(['email' => 'Too many wrong codes. Try again in a few minutes, or ask an admin to reset your two-factor.']);
        }

        if (! TwoFactor::check($user, $data['code'])) {
            RateLimiter::hit($key, 15 * 60);
            Audit::record('auth.2fa_failed', $user);

            return back()->withErrors(['code' => "That code isn't right. Try the next one from your app, or a recovery code."]);
        }

        RateLimiter::clear($key);
        $remember = (bool) $request->session()->pull(self::PENDING)['remember'];

        return AuthController::finishSignIn($request, $user, $remember, 'password');
    }

    /** The person who passed the password step, if it's still fresh and they still have two-factor. */
    private function pending(Request $request): ?User
    {
        $p = $request->session()->get(self::PENDING);
        if (! is_array($p)) {
            return null;
        }
        $user = now()->timestamp - ($p['at'] ?? 0) <= self::MINUTES * 60 ? User::find($p['id'] ?? 0) : null;
        if (! $user?->hasTwoFactor()) {
            $request->session()->forget(self::PENDING);

            return null;
        }

        return $user;
    }
}
