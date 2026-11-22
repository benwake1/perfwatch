<?php

namespace App\Support;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;

/** The visitor's real IP, without believing headers from just anyone. */
class ClientIp
{
    /** https://www.cloudflare.com/ips/ (checked 22 Nov 2026). */
    public const CLOUDFLARE = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
        '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
        '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
        '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    /** Loopback and private networks: a reverse proxy on this machine or the local network. */
    public const PRIVATE = ['127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '::1', 'fc00::/7'];

    /**
     * The proxies to trust, from perf.trusted_proxies: "*" for any (only when
     * the server can't be reached except through the proxy), or a comma list
     * of IPs/CIDRs where "cloudflare" and "private" stand for the lists above.
     */
    public static function trustedProxies(): array|string
    {
        $setting = trim((string) config('perf.trusted_proxies', 'cloudflare,private'));
        if ($setting === '*' || $setting === '**') {
            return $setting;
        }
        $list = [];
        foreach (array_filter(array_map('trim', explode(',', $setting))) as $item) {
            $list = array_merge($list, match (strtolower($item)) {
                'cloudflare' => self::CLOUDFLARE,
                'private' => self::PRIVATE,
                default => [$item],
            });
        }

        return $list;
    }

    /**
     * The visitor's IP. CF-Connecting-IP counts only when the request really
     * came from Cloudflare; otherwise anyone could send it to dodge the
     * beacon limit or a site's exclusions.
     */
    public static function of(Request $request): string
    {
        $peer = (string) $request->server('REMOTE_ADDR');
        $cf = (string) $request->header('CF-Connecting-IP');
        if ($cf !== '' && $peer !== '' && IpUtils::checkIp($peer, self::CLOUDFLARE) && filter_var($cf, FILTER_VALIDATE_IP)) {
            return $cf;
        }

        return (string) $request->ip();
    }
}
