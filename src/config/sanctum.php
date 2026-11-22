<?php

// Personal access tokens for the MCP server (/mcp) only. No cookie or SPA
// login: the dashboard keeps its own session, and a token is the only way in.
return [
    'stateful' => [],
    'guard' => [],
    'expiration' => null,
    'token_prefix' => env('SANCTUM_TOKEN_PREFIX', 'pw_'),
    'routes' => false,
    'middleware' => [
        'authenticate_session' => Laravel\Sanctum\Http\Middleware\AuthenticateSession::class,
        'encrypt_cookies' => Illuminate\Cookie\Middleware\EncryptCookies::class,
        'validate_csrf_token' => Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
    ],
];
