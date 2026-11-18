<?php

namespace App\Support;

/** Which single sign-on providers are configured, and who may self-register through them. */
class Sso
{
    public const LABELS = ['google' => 'Google', 'github' => 'GitHub'];

    /** @return string[] provider names with credentials set */
    public static function providers(): array
    {
        return array_values(array_filter(
            array_keys(self::LABELS),
            fn ($p) => config("perf.sso.$p.client_id") && config("perf.sso.$p.client_secret"),
        ));
    }

    public static function enabled(string $provider): bool
    {
        return in_array($provider, self::providers(), true);
    }

    /** Can someone with this email create an account by signing in with SSO? */
    public static function domainAllowed(string $email): bool
    {
        $domain = strtolower(substr(strrchr($email, '@') ?: '', 1));

        return $domain !== '' && in_array($domain, config('perf.sso.domains', []), true);
    }
}
