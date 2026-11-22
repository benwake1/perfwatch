<?php

namespace App\Http\Middleware;

use App\Support\ClientIp;
use Illuminate\Http\Middleware\TrustProxies as Middleware;

/**
 * Which addresses may tell us the visitor's IP (X-Forwarded-For). Trusting
 * everyone let anyone who reaches the server directly, not through
 * Cloudflare, pick their own IP and slip past the sign-in limits. By default
 * that's Cloudflare and private networks (a proxy on the same machine or
 * network); TRUSTED_PROXIES in .env overrides it (see config/perf.php).
 */
class TrustProxies extends Middleware
{
    protected function proxies()
    {
        return ClientIp::trustedProxies();
    }
}
