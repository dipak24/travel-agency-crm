<?php

use App\Http\Middleware\EnsurePlanFeature;
use App\Http\Middleware\PublicApiCors;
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
        // The reverse proxy / load balancer tells Laravel the visitor's IP and scheme. Only proxies on a
        // private network are believed (TRUSTED_PROXIES overrides), so a visitor can't fake their IP
        // to get round the rate limits. X-Forwarded-Host is never read: the host picks the agency.
        $middleware->trustProxies(
            at: array_map('trim', explode(',', env('TRUSTED_PROXIES') ?: '127.0.0.1,::1,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16')),
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_PORT,
        );

        // `unsubscribe` also takes RFC 8058 one-click POSTs from mail providers, authorized by its URL signature.
        // Gateway return URLs may be POSTed to cross-site; PostedReturnController only redirects them to their GET route.
        $middleware->append(PublicApiCors::class);
        $middleware->alias(['plan' => EnsurePlanFeature::class]);

        $middleware->validateCsrfTokens(except: ['webhooks/*', 'unsubscribe', 'subscribers/unsubscribe/*', 'pay/*/*/return', 'portal/pay/*/*/return']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request): bool => $request->is('api/*') || $request->expectsJson()
        );
    })->create();
