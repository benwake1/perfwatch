<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Traffic a site leaves out of its data, such as the owner's office or a
 * monitoring service. One rule per line: an IP address or range (CIDR) is
 * matched against the visitor's address, anything else against their user
 * agent, ignoring case.
 */
class Exclude
{
    public const MAX_RULES = 50;

    /** The address a beacon from this browser would arrive from: behind Cloudflare, the visitor's own. */
    public static function clientIp(Request $request): string
    {
        return (string) ($request->header('CF-Connecting-IP') ?: $request->ip());
    }

    /**
     * The address to suggest for "leave out my visits". IPv6 addresses usually
     * change within a household's /64 every day or so, so suggest the range.
     */
    public static function suggest(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $packed = inet_pton($ip);

            return inet_ntop(substr($packed, 0, 8).str_repeat("\0", 8)).'/64';
        }

        return $ip;
    }

    /** @return list<string> the rules in a textarea, cleaned up; throws on a rule that can't be right */
    public static function parse(string $text, string $field = 'exclude'): array
    {
        $rules = [];
        foreach (preg_split('/\r?\n/', $text) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (self::looksLikeIp($line) && ! self::isIpRule($line)) {
                throw ValidationException::withMessages([$field => "\"$line\" looks like an IP address but isn't a valid one or a valid range."]);
            }
            if (! self::isIpRule($line) && mb_strlen($line) < 4) {
                throw ValidationException::withMessages([$field => "\"$line\" is too short: it would match too many browsers. Use at least 4 characters."]);
            }
            if (mb_strlen($line) > 200) {
                throw ValidationException::withMessages([$field => 'Each line can be at most 200 characters.']);
            }
            $rules[] = $line;
        }
        $rules = array_values(array_unique($rules));
        if (count($rules) > self::MAX_RULES) {
            throw ValidationException::withMessages([$field => 'At most '.self::MAX_RULES.' lines.']);
        }

        return $rules;
    }

    /** @return array{ips: list<string>, agents: list<string>} split once, for the cached site lookup */
    public static function compile(array $rules): array
    {
        $ips = $agents = [];
        foreach ($rules as $r) {
            if (self::isIpRule($r)) {
                $ips[] = $r;
            } else {
                $agents[] = mb_strtolower($r);
            }
        }

        return ['ips' => $ips, 'agents' => $agents];
    }

    public static function matches(array $compiled, string $ip, string $userAgent): bool
    {
        if ($compiled['ips'] && $ip !== '' && IpUtils::checkIp($ip, $compiled['ips'])) {
            return true;
        }
        if ($compiled['agents'] && $userAgent !== '') {
            $ua = mb_strtolower($userAgent);
            foreach ($compiled['agents'] as $needle) {
                if (str_contains($ua, $needle)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function isIpRule(string $r): bool
    {
        [$addr, $bits] = array_pad(explode('/', $r, 2), 2, null);
        if (! filter_var($addr, FILTER_VALIDATE_IP)) {
            return false;
        }
        if ($bits === null) {
            return true;
        }
        $max = str_contains($addr, ':') ? 128 : 32;

        return ctype_digit($bits) && (int) $bits >= 8 && (int) $bits <= $max;
    }

    private static function looksLikeIp(string $r): bool
    {
        return (bool) preg_match('#^[0-9.]+(/\d*)?$|^[0-9a-f:]*:[0-9a-f:.]*(/\d*)?$#i', $r);
    }
}
