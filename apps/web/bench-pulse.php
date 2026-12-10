<?php

declare(strict_types=1);

/**
 * D-010 / rule L п.6: p95 of a live endpoint, measured through the HTTP kernel.
 *
 * The dev database has no Sanctum personal access tokens, so the request is dispatched through the kernel with
 * an authenticated user instead of over a socket: routing, middleware, guard and controller are all included,
 * the TCP hops are not. The number is labelled that way wherever it is reported.
 *
 * Usage: docker compose exec -T web php bench-pulse.php [iterations] [path]
 *        default path: /api/v1/market/pulse
 */

require __DIR__ . '/vendor/autoload.php';

$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);

$iterations = (int) ($argv[1] ?? 40);
$path = (string) ($argv[2] ?? '/api/v1/market/pulse');
$user = App\Models\User::where('email', 'analyst@memeos.local')->firstOrFail();

$times = [];
for ($i = 0; $i < $iterations; $i++) {
    $request = Illuminate\Http\Request::create($path, 'GET', [], [], [], [
        'HTTP_ACCEPT' => 'application/json',
    ]);

    $started = microtime(true);
    $app['auth']->guard('web')->setUser($user);
    $response = $kernel->handle($request);
    $times[] = (microtime(true) - $started) * 1000;

    if ($response->getStatusCode() !== 200) {
        fwrite(STDERR, sprintf("request %d returned %d: %s\n", $i, $response->getStatusCode(), substr((string) $response->getContent(), 0, 200)));
        exit(1);
    }
}

sort($times);
$n = count($times);
printf("requests: %d\n", $n);
printf("p50: %.1f ms\n", $times[intdiv($n, 2)]);
printf("p95: %.1f ms\n", $times[min($n - 1, (int) ($n * 0.95))]);
printf("max: %.1f ms\n", $times[$n - 1]);
