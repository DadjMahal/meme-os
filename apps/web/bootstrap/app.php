<?php

use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;

// Task W-030 (ADR/lead review Z-1): the app is served through the shared edge proxy, which terminates
// TLS and forwards plain HTTP to this container. Without trusted proxies Laravel builds absolute URLs
// from the scheme it sees (http), so the https page references http:// assets and the browser blocks
// them as mixed content -> an empty screen.
//
// The list comes from TRUSTED_PROXIES (loopback + the Docker private ranges by default) and never
// contains a wildcard. Entries may be addresses or CIDR blocks, comma separated.
$trustedProxies = array_values(array_filter(array_map(
    'trim',
    explode(',', (string) (getenv('TRUSTED_PROXIES') ?: '127.0.0.1/8,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16,::1/128'))
)));

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) use ($trustedProxies) {
        // Only X-Forwarded-* from these peers is honoured; a request from anywhere else keeps its own
        // scheme and host, so the header cannot be spoofed from the outside.
        $middleware->trustProxies(at: $trustedProxies);

        $middleware->web(append: [
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        // First-party SPA: the browser calls /api/v1 with the session cookie (ADR-0009),
        // never with a bearer token. Sanctum validates the stateful domains list.
        $middleware->statefulApi();
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
