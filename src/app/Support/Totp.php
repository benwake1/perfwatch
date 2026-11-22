<?php

namespace App\Support;

/**
 * Time-based one-time passwords (RFC 6238), the kind authenticator apps make:
 * HMAC-SHA1, 6 digits, 30-second steps. Written here rather than pulling in a
 * library: it's a few lines and the RFC has test vectors (see the tests).
 */
class Totp
{
    public const PERIOD = 30;

    public const DIGITS = 6;

    /** Steps either side of now that still count, for a slightly wrong phone clock. */
    public const WINDOW = 1;

    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** A new random secret, 160 bits, in base32 (what authenticator apps expect). */
    public static function newSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    /** The 6-digit code for a moment (a Unix time, default now). */
    public static function code(string $secret, ?int $time = null): string
    {
        return self::codeForStep($secret, intdiv($time ?? time(), self::PERIOD));
    }

    public static function codeForStep(string $secret, int $step): string
    {
        $hash = hash_hmac('sha1', pack('J', $step), self::base32Decode($secret), true);
        $offset = ord($hash[19]) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24) | (ord($hash[$offset + 1]) << 16) | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);

        return str_pad((string) ($value % (10 ** self::DIGITS)), self::DIGITS, '0', STR_PAD_LEFT);
    }

    /**
     * The step a code belongs to (within ±1 of now), or null if it's wrong or
     * not newer than $afterStep (the last step already used).
     */
    public static function verify(string $secret, string $code, ?int $afterStep = null, ?int $time = null): ?int
    {
        $code = preg_replace('/\s+/', '', $code);
        if (! preg_match('/^\d{6}$/', $code)) {
            return null;
        }
        $now = intdiv($time ?? time(), self::PERIOD);
        $found = null;
        // Check every step so the time taken doesn't show which one matched.
        for ($step = $now - self::WINDOW; $step <= $now + self::WINDOW; $step++) {
            if (hash_equals(self::codeForStep($secret, $step), $code) && ($afterStep === null || $step > $afterStep)) {
                $found = $step;
            }
        }

        return $found;
    }

    /** The otpauth:// link that authenticator apps (and QR codes) understand. */
    public static function uri(string $secret, string $account, string $issuer = 'PerfWatch'): string
    {
        return 'otpauth://totp/'.rawurlencode("$issuer:$account").'?'.http_build_query([
            'secret' => $secret, 'issuer' => $issuer, 'algorithm' => 'SHA1', 'digits' => self::DIGITS, 'period' => self::PERIOD,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public static function base32Encode(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0'))];
        }

        return $out;
    }

    public static function base32Decode(string $text): string
    {
        $bits = '';
        foreach (str_split(strtoupper(rtrim($text, '='))) as $c) {
            $i = strpos(self::ALPHABET, $c);
            if ($i !== false) {
                $bits .= str_pad(decbin($i), 5, '0', STR_PAD_LEFT);
            }
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }

        return $out;
    }
}
