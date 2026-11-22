<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Sso;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;

class AuthController extends Controller
{
    /** Failed sign-ins for one email in 15 minutes before it's locked for the rest of them. */
    public const FAILS_PER_ACCOUNT = 10;

    public function showLogin()
    {
        // Fresh install: create the first admin instead.
        if (! User::query()->exists()) {
            return redirect()->route('setup');
        }

        return Inertia::render('Login', [
            'providers' => array_map(fn ($p) => ['label' => Sso::LABELS[$p], 'href' => route('sso.redirect', $p, false)], Sso::providers()),
        ]);
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);
        $credentials['email'] = strtolower($credentials['email']);

        // Per account as well as per IP (the route's throttle), so guessing one password from many addresses stalls too.
        $key = 'login:'.sha1($credentials['email']);
        if (RateLimiter::tooManyAttempts($key, self::FAILS_PER_ACCOUNT)) {
            $minutes = (int) ceil(RateLimiter::availableIn($key) / 60);

            return back()
                ->withErrors(['email' => "Too many failed sign-ins for this account. Try again in $minutes minutes, or ask an admin to reset your password."])
                ->onlyInput('email');
        }

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            RateLimiter::hit($key, 15 * 60);

            return back()
                ->withErrors(['email' => "That email and password don't match an account."])
                ->onlyInput('email');
        }

        RateLimiter::clear($key);

        return $this->signedIn($request);
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    public function showSetup()
    {
        abort_if(User::query()->exists(), 404);

        return Inertia::render('Setup');
    }

    public function setup(Request $request)
    {
        abort_if(User::query()->exists(), 404);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'confirmed', Password::min(10)],
        ]);

        $user = User::create([
            'name' => $data['name'],
            'email' => strtolower($data['email']),
            'password' => $data['password'],
            'role' => 'admin',
        ]);

        Auth::login($user, true);

        return $this->signedIn($request)->with('status', 'Your admin account is ready. Add your first site to get started.');
    }

    /** Shared by password and SSO sign-in. */
    public static function finishSignIn(Request $request, User $user, bool $remember = true)
    {
        Auth::login($user, $remember);

        return (new self)->signedIn($request);
    }

    private function signedIn(Request $request)
    {
        $request->session()->regenerate();
        Auth::user()->forceFill(['last_login_at' => now()])->save();

        return redirect()->intended(route('sites'));
    }
}
