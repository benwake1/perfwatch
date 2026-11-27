<?php

namespace App\Http\Controllers;

use App\Support\Brand;
use App\Models\User;
use App\Support\Sso;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Throwable;

/** Sign in with Google or GitHub (Laravel Socialite). */
class SsoController extends Controller
{
    public function redirect(string $provider)
    {
        abort_unless(Sso::enabled($provider), 404);

        return Socialite::driver($provider)->redirect();
    }

    public function callback(Request $request, string $provider)
    {
        abort_unless(Sso::enabled($provider), 404);
        $label = Sso::LABELS[$provider];

        try {
            $remote = Socialite::driver($provider)->user();
        } catch (Throwable $e) {
            report($e);

            return $this->fail("Signing in with $label didn't work. Please try again.");
        }

        $email = strtolower((string) $remote->getEmail());
        if ($email === '') {
            return $this->fail("$label didn't share an email address, so we can't match you to an account.");
        }
        // Accounts are matched by email, so it must be one the provider has checked belongs to them.
        // (Socialite's GitHub driver already only returns a verified primary address.)
        if ($provider === 'google' && ! filter_var($remote->user['email_verified'] ?? $remote->user['verified_email'] ?? false, FILTER_VALIDATE_BOOL)) {
            return $this->fail("Google hasn't verified $email, so we can't match you to an account.");
        }

        $user = User::where('email', $email)->first();

        if (! $user) {
            if (! Sso::domainAllowed($email)) {
                return $this->fail("There's no ".Brand::name()." account for $email. Ask an admin to add you.");
            }

            // Allowed domain: create a viewer account on first sign-in.
            $user = User::create([
                'name' => $remote->getName() ?: Str::before($email, '@'),
                'email' => $email,
                'password' => Str::random(48), // never used; they sign in with SSO
                'role' => 'viewer',
            ]);
        }

        return AuthController::finishSignIn($request, $user);
    }

    private function fail(string $message)
    {
        return redirect()->route('login')->withErrors(['email' => $message]);
    }
}
