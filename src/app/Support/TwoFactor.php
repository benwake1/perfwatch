<?php

namespace App\Support;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Str;

/** Two-factor sign-in for password users: the app-wide setting and one person's codes. */
class TwoFactor
{
    public const SETTING = 'require_two_factor';

    public const RECOVERY_CODES = 10;

    /** Admin setting: password sign-ins need two-factor. SSO sign-ins don't (the provider handles it). */
    public static function required(): bool
    {
        return Setting::get(self::SETTING) === '1';
    }

    /** True when this person must set it up before using the app. */
    public static function mustSetUp(User $user): bool
    {
        return self::required() && ! $user->hasTwoFactor() && $user->last_login_via !== 'sso';
    }

    /** Start setting up: a fresh secret, not on until a code from the app confirms it. */
    public static function begin(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => Totp::newSecret(), 'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null, 'two_factor_last_step' => null,
        ])->save();
    }

    /** Turn on after a correct code. Returns the recovery codes, to be shown once. */
    public static function confirm(User $user, int $step): array
    {
        $user->forceFill(['two_factor_confirmed_at' => now(), 'two_factor_last_step' => $step])->save();

        return self::newRecoveryCodes($user);
    }

    public static function disable(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => null, 'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null, 'two_factor_last_step' => null,
        ])->save();
    }

    /** Ten new one-time codes replace the old ones. Only hashes are kept. */
    public static function newRecoveryCodes(User $user): array
    {
        $codes = array_map(fn () => strtolower(Str::random(5).'-'.Str::random(5)), range(1, self::RECOVERY_CODES));
        $user->forceFill(['two_factor_recovery_codes' => array_map([self::class, 'hashCode'], $codes)])->save();

        return $codes;
    }

    /**
     * An app code or a recovery code. A used app code or recovery code can't be used again.
     * The codes are random, so a keyed hash is enough (no slow password hash needed).
     */
    public static function check(User $user, string $input): bool
    {
        if (! $user->hasTwoFactor()) {
            return false;
        }
        if ($step = Totp::verify($user->two_factor_secret, $input, $user->two_factor_last_step)) {
            $user->forceFill(['two_factor_last_step' => $step])->save();

            return true;
        }

        $hash = self::hashCode($input);
        $codes = $user->two_factor_recovery_codes ?? [];
        foreach ($codes as $i => $stored) {
            if (hash_equals($stored, $hash)) {
                unset($codes[$i]);
                $user->forceFill(['two_factor_recovery_codes' => array_values($codes)])->save();

                return true;
            }
        }

        return false;
    }

    public static function recoveryLeft(User $user): int
    {
        return count($user->two_factor_recovery_codes ?? []);
    }

    private static function hashCode(string $code): string
    {
        return hash_hmac('sha256', strtolower(preg_replace('/[\s-]+/', '', $code)), (string) config('app.key'));
    }
}
