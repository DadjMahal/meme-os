<?php

declare(strict_types=1);

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app['auth']->guard('web')->setUser(App\Models\User::where('email', 'analyst@memeos.local')->first());

$paths = $argv[1] ?? '';
foreach ($paths === '' ? [] : explode(',', $paths) as $path) {
    $response = $kernel->handle(Illuminate\Http\Request::create($path, 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']));
    $body = json_decode((string) $response->getContent(), true);
    $rows = $body['data']['rows'] ?? $body['data']['items'] ?? $body['data']['bars'] ?? $body['data']['pairs'] ?? [];
    echo $path, ' -> ', $response->getStatusCode(), ' rows=', count($rows), ' origin=', $body['meta']['origin'] ?? '?', PHP_EOL;
    if ($response->getStatusCode() >= 300) {
        echo substr((string) $response->getContent(), 0, 300), PHP_EOL;
    }
}
