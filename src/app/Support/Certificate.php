<?php

namespace App\Support;

use App\Models\Site;
use Closure;
use Illuminate\Support\Carbon;

/**
 * The site's HTTPS certificate, read alongside uptime checks. Warns at 14 and
 * 3 days before it expires, and when it has expired: once each, until renewed.
 */
class Certificate
{
    public const CHECK_EVERY_HOURS = 6;

    /** Warning levels, in days left. 0 means it has expired. */
    public const WARN_DAYS = [14, 3, 0];

    /** Tests swap the network read for this: fn (string $host) => ['expires' => Carbon, 'issuer' => string] or null. */
    public static ?Closure $reader = null;

    public static function due(Site $site, Carbon $now): bool
    {
        return $site->uptime_enabled && str_starts_with($site->origin, 'https://')
            && (! $site->cert_checked_at || $site->cert_checked_at->lte($now->copy()->subHours(self::CHECK_EVERY_HOURS)));
    }

    /**
     * Connect and read the certificate the server presents for the host.
     * Verification is off so an expired or broken certificate can still be read.
     */
    public static function read(string $host, int $port = 443): ?array
    {
        if (self::$reader) {
            return (self::$reader)($host);
        }
        $ctx = stream_context_create(['ssl' => [
            'capture_peer_cert' => true, 'verify_peer' => false, 'verify_peer_name' => false,
            'SNI_enabled' => true, 'peer_name' => $host,
        ]]);
        $sock = @stream_socket_client("ssl://$host:$port", $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $ctx);
        if (! $sock) {
            return null;
        }
        $cert = stream_context_get_params($sock)['options']['ssl']['peer_certificate'] ?? null;
        fclose($sock);
        $info = $cert ? openssl_x509_parse($cert) : false;
        if (! $info || empty($info['validTo_time_t'])) {
            return null;
        }
        $issuer = $info['issuer']['O'] ?? $info['issuer']['CN'] ?? '';

        return ['expires' => Carbon::createFromTimestampUTC($info['validTo_time_t']), 'issuer' => mb_substr(is_array($issuer) ? implode(', ', $issuer) : (string) $issuer, 0, 200)];
    }

    /** Whole days left (negative once expired). */
    public static function daysLeft(Carbon $expires, Carbon $now): int
    {
        return (int) floor(($expires->getTimestamp() - $now->getTimestamp()) / 86400);
    }

    /** The warning level for this expiry: 14, 3, 0 or null when there's nothing to say. */
    public static function level(Carbon $expires, Carbon $now): ?int
    {
        if ($expires->lte($now)) {
            return 0;
        }
        $days = self::daysLeft($expires, $now);
        foreach ([3, 14] as $t) {
            if ($days < $t) {
                return $t;
            }
        }

        return null;
    }

    /**
     * Save what was read and return the warning to send now, if any.
     * A certificate that couldn't be read keeps the last known expiry.
     */
    public static function apply(Site $site, ?array $cert, Carbon $now): ?int
    {
        $site->cert_checked_at = $now;
        if ($cert) {
            $site->cert_expires_at = $cert['expires'];
            $site->cert_issuer = $cert['issuer'] ?: null;
        }
        $warn = null;
        if ($site->cert_expires_at) {
            $level = self::level($site->cert_expires_at, $now);
            if ($level === null) {
                $site->cert_alerted = null; // renewed, or never close
            } elseif ($site->cert_alerted === null || $level < $site->cert_alerted) {
                $site->cert_alerted = $warn = $level;
            }
        }
        $site->save();

        return $warn;
    }

    public static function notify(Site $site, int $level, Carbon $now): array
    {
        $date = $site->cert_expires_at->utc()->format('j M Y, H:i').' UTC';
        $days = self::daysLeft($site->cert_expires_at, $now);
        $host = $site->host();
        if ($level === 0) {
            $subject = "{$site->name}: HTTPS certificate has expired";
            $text = "The certificate for $host expired on $date. Visitors now see a security warning instead of the site. Renew it as soon as you can.";
        } else {
            $left = $days <= 0 ? 'less than a day' : ($days === 1 ? '1 day' : "$days days");
            $subject = "{$site->name}: HTTPS certificate expires in $left";
            $text = "The certificate for $host expires on $date. If it isn't renewed by then, visitors will see a security warning instead of the site."
                .($site->cert_issuer ? " It was issued by {$site->cert_issuer}; check that automatic renewal is working." : '');
        }

        return [$subject, Uptime::tell($site, $subject, $text."\n\n".route('site.uptime', $site))];
    }
}
