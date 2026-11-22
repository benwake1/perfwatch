<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs first for /mcp. Connector UIs vary in how they send a fixed token, so
 * it's also accepted as a bare "pw_..." Authorization value or an X-API-Key
 * header. PerfWatch has no OAuth, so the 401 doesn't carry the Bearer
 * challenge that laravel/mcp adds: clients such as claude.ai read that as
 * "sign in with OAuth" and never send the token they were given.
 */
class McpAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->path() !== 'mcp') {
            return $next($request);
        }

        $auth = trim((string) $request->headers->get('Authorization'));
        $key = trim((string) $request->headers->get('X-API-Key'));
        if ($auth === '' && $key !== '') {
            $request->headers->set('Authorization', 'Bearer '.$key);
        } elseif ($auth !== '' && ! preg_match('/^Bearer\s/i', $auth)) {
            $request->headers->set('Authorization', 'Bearer '.$auth);
        }

        $response = $next($request);
        if ($response->getStatusCode() === 401) {
            $response->headers->remove('WWW-Authenticate');
        }

        if (config('perf.mcp_log')) {
            $this->log($request, $response, $auth, $key);
        }

        return $response;
    }

    /** The shape of each request, never the token, to see what a client sends. */
    private function log(Request $request, Response $response, string $auth, string $key): void
    {
        $shape = match (true) {
            $auth === '' => $key === '' ? 'none' : 'x-api-key '.(str_starts_with($key, 'pw_') ? 'pw_' : 'other'),
            (bool) preg_match('/^Bearer\s+pw_/i', $auth) => 'bearer pw_',
            (bool) preg_match('/^Bearer\s/i', $auth) => 'bearer other',
            str_starts_with($auth, 'pw_') => 'bare pw_',
            default => 'other',
        };
        $body = json_decode((string) $request->getContent(), true);
        $error = $response->getStatusCode() >= 400 ? mb_substr((string) $response->getContent(), 0, 200) : '';

        Log::warning('mcp request', [ // warning: the server only keeps warnings and up
            'method' => $request->method(),
            'rpc' => is_array($body) ? ($body['method'] ?? null) : null,
            'status' => $response->getStatusCode(),
            'token' => $shape,
            'origin' => $request->headers->get('Origin'),
            'agent' => mb_substr((string) $request->userAgent(), 0, 120),
            'protocol' => $request->headers->get('MCP-Protocol-Version'),
            'headers' => array_values(array_diff(array_keys($request->headers->all()), ['authorization', 'x-api-key', 'cookie'])),
            'error' => $error,
        ]);
    }
}
