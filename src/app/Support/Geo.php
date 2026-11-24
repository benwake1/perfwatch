<?php

namespace App\Support;

use MaxMind\Db\Reader;
use Throwable;

/**
 * Country from an IP address, for sites not behind Cloudflare (which sends
 * CF-IPCountry itself). Uses DB-IP's free country database, downloaded by
 * perf:geoip. Only the two-letter country is kept; the address never is.
 *
 * IP geolocation by DB-IP (https://db-ip.com), licensed CC BY 4.0.
 */
class Geo
{
    private static Reader|false|null $reader = null;

    public static function path(): string
    {
        return storage_path('geo/country.mmdb');
    }

    public static function enabled(): bool
    {
        return (bool) config('perf.geoip', true);
    }

    /** Two-letter country code, or '' when unknown, private, switched off or the database isn't there yet. */
    public static function country(string $ip): string
    {
        if (! self::enabled() || $ip === '' || ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return '';
        }
        $reader = self::reader();
        if (! $reader) {
            return '';
        }
        try {
            $code = $reader->get($ip)['country']['iso_code'] ?? '';
        } catch (Throwable) {
            return '';
        }

        return is_string($code) && preg_match('/^[A-Z]{2}$/', $code) ? $code : '';
    }

    private static function reader(): ?Reader
    {
        if (self::$reader === null) {
            try {
                self::$reader = is_file(self::path()) ? new Reader(self::path()) : false;
            } catch (Throwable) {
                self::$reader = false;
            }
        }

        return self::$reader ?: null;
    }

    /** For tests and after a new download in the same process. */
    public static function reset(): void
    {
        self::$reader = null;
    }
}
