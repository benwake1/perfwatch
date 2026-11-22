<?php

namespace App\Http\Controllers;

use App\Support\Audit;
use App\Support\Totp;
use App\Support\TwoFactor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/** Set up, turn off and re-issue recovery codes for your own two-factor. */
class AccountTwoFactorController extends Controller
{
    /** Step 1: make a secret. It isn't on until a code from the app confirms it. */
    public function begin(Request $request)
    {
        $user = $request->user();
        if ($user->hasTwoFactor()) {
            return back()->withErrors(['two_factor' => 'Two-factor is already on.']);
        }
        TwoFactor::begin($user);

        return back();
    }

    /** Step 2: a code from the app proves it's set up, then it's on and the recovery codes are shown once. */
    public function confirm(Request $request)
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);
        $user = $request->user();
        if ($user->hasTwoFactor() || $user->two_factor_secret === null) {
            return back()->withErrors(['code' => 'Start the setup first.']);
        }
        $this->throttle($request, 'code');

        $step = Totp::verify($user->two_factor_secret, $data['code']);
        if ($step === null) {
            RateLimiter::hit($this->key($request), 15 * 60);

            return back()->withErrors(['code' => "That code isn't right. Check the secret was added to your app, and that your phone's clock is set automatically."]);
        }
        RateLimiter::clear($this->key($request));
        $codes = TwoFactor::confirm($user, $step);
        Audit::record('auth.2fa_enabled', $user);

        return back()->with('recovery_codes', $codes)
            ->with('status', 'Two-factor is on. Save your recovery codes now: they won’t be shown again.');
    }

    /** Turn off (or cancel an unfinished setup). Needs your password or a code. */
    public function disable(Request $request)
    {
        $user = $request->user();
        if ($user->hasTwoFactor()) {
            $this->proveItsYou($request);
        }
        $was = $user->hasTwoFactor();
        TwoFactor::disable($user);
        if ($was) {
            Audit::record('auth.2fa_disabled', $user);
        }

        return back()->with('status', $user->hasTwoFactor() ? 'Two-factor is on.' : 'Two-factor is off.');
    }

    public function recoveryCodes(Request $request)
    {
        $user = $request->user();
        abort_unless($user->hasTwoFactor(), 404);
        $this->proveItsYou($request);
        $codes = TwoFactor::newRecoveryCodes($user);
        Audit::record('auth.2fa_recovery_codes', $user);

        return back()->with('recovery_codes', $codes)
            ->with('status', 'New recovery codes made. The old ones no longer work. Save these now: they won’t be shown again.');
    }

    /** Your password, or a code from the app or a recovery code. */
    private function proveItsYou(Request $request): void
    {
        $data = $request->validate(['password' => ['nullable', 'string'], 'code' => ['nullable', 'string', 'max:40']]);
        $user = $request->user();
        $this->throttle($request, 'password');

        $ok = ($data['code'] ?? '') !== '' ? TwoFactor::check($user, $data['code'])
            : (($data['password'] ?? '') !== '' && Hash::check($data['password'], $user->password));
        if (! $ok) {
            RateLimiter::hit($this->key($request), 15 * 60);

            throw ValidationException::withMessages(['password' => "Enter your password, or a code from your app, to do this. What you entered isn't right."]);
        }
        RateLimiter::clear($this->key($request));
    }

    private function key(Request $request): string
    {
        return 'two-factor-account:'.$request->user()->id;
    }

    /** Wrong guesses from a signed-in session are limited too (a stolen session shouldn't be able to guess a code). */
    private function throttle(Request $request, string $field): void
    {
        if (RateLimiter::tooManyAttempts($this->key($request), TwoFactorController::FAILS)) {
            throw ValidationException::withMessages([$field => 'Too many wrong tries. Wait a few minutes and try again.']);
        }
    }
}
