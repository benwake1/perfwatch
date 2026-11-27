<?php

namespace App\Support;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;

/**
 * Outgoing email (SMTP) set up from Settings, encrypted in the database. When
 * nothing is saved, the MAIL_* values from .env apply as before.
 */
class MailSettings
{
    public const FIELDS = [
        'mail_host' => false, 'mail_port' => false, 'mail_encryption' => false, // tls, ssl or none
        'mail_username' => false, 'mail_password' => true,
        'mail_from_address' => false, 'mail_from_name' => false,
    ];

    private const CACHE = 'perf:mail_settings';

    public static function all(): array
    {
        $out = [];
        foreach (array_keys(self::FIELDS) as $key) {
            $out[substr($key, 5)] = Setting::get($key) ?? '';
        }

        return $out;
    }

    public static function saved(): bool
    {
        return (self::cached()['host'] ?? '') !== '';
    }

    public static function save(array $values): void
    {
        foreach (self::FIELDS as $key => $secret) {
            $short = substr($key, 5);
            if (! array_key_exists($short, $values) || ($secret && ($values[$short] ?? '') === '')) {
                continue;
            }
            Setting::put($key, $values[$short] === null ? null : (string) $values[$short]);
        }
        Cache::forget(self::CACHE);
    }

    public static function clear(): void
    {
        foreach (array_keys(self::FIELDS) as $key) {
            Setting::put($key, null);
        }
        Cache::forget(self::CACHE);
    }

    /** Point Laravel's mailer at the saved SMTP server. Called on every boot; reads a cached copy. */
    public static function apply(): void
    {
        try {
            $s = self::cached();
        } catch (\Throwable) {
            return; // database not ready yet (first start, migrations)
        }
        if (($s['host'] ?? '') === '') {
            return;
        }
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.scheme' => $s['encryption'] === 'ssl' ? 'smtps' : 'smtp',
            'mail.mailers.smtp.host' => $s['host'],
            'mail.mailers.smtp.port' => (int) ($s['port'] ?: ($s['encryption'] === 'ssl' ? 465 : 587)),
            'mail.mailers.smtp.username' => $s['username'] ?: null,
            'mail.mailers.smtp.password' => $s['password'] ?: null,
            'mail.from.address' => $s['from_address'] ?: config('mail.from.address'),
            'mail.from.name' => $s['from_name'] ?: Brand::name(),
        ]);
    }

    private static function cached(): array
    {
        return Cache::rememberForever(self::CACHE, fn () => self::all());
    }
}
