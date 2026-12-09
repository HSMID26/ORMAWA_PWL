<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // AUD-M01: hanya percayai proxy yang dideklarasikan di TRUSTED_PROXIES (comma-separated / '*').
        $trustedProxies = env('TRUSTED_PROXIES');
        if (is_string($trustedProxies) && trim($trustedProxies) !== '') {
            $middleware->trustProxies(at: trim($trustedProxies) === '*'
                ? '*'
                : array_map('trim', explode(',', $trustedProxies)));
        }

        // Global Security Headers & HTTPS Enforcement
        $middleware->append(\App\Http\Middleware\SecurityHeadersMiddleware::class);

        // Aliases
        $middleware->alias([
            'active.org' => \App\Http\Middleware\EnsureActiveOrganization::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
