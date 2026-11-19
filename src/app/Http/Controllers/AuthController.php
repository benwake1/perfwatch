<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Sso;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;

class AuthController extends Controller
{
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

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            return back()
                ->withErrors(['email' => "That email and password don't match an account."])
                ->onlyInput('email');
        }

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
