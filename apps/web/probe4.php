<?php

declare(strict_types=1);

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app['auth']->guard('web')->setUser(App\Models\User::where('email', 'analyst@memeos.local')->first());

foreach (['/api/v1/tokens/token:demo-organic/timeline', '/api/v1/wallets/wallet:pump-leader/equity-curve'] as $path) {
    $response = $kernel->handle(Illuminate\Http\Request::create($path, 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']));
    $body = json_decode((string) $response->getContent(), true);
    $points = $body['data']['series'][0]['points'] ?? [];
    echo $path, ' status=', $response->getStatusCode(), ' points=', count($points), ' first=', json_encode($points[0] ?? null), PHP_EOL;
}
