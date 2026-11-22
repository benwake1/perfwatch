<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->trustProxies(at: '*');
        // Outermost for /mcp: sees every request and the final response (see the class).
        $middleware->prepend(\App\Http\Middleware\McpAccess::class);
        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo('/');
        $middleware->web(append: [\App\Http\Middleware\HandleInertiaRequests::class]);
        $middleware->alias(['auth.share' => \App\Http\Middleware\AuthOrShareLink::class]);
        // Check access before route model binding, so guests can't probe which site ids exist.
        $middleware->prependToPriorityList(\Illuminate\Routing\Middleware\SubstituteBindings::class, \App\Http\Middleware\AuthOrShareLink::class);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // The MCP endpoint answers in JSON (a 401 without a token), never with a redirect to the login page.
        $exceptions->shouldRenderJsonWhen(fn ($request) => $request->is('mcp') || $request->expectsJson());
    })->create();
