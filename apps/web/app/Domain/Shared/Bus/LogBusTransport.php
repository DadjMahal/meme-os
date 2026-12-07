<?php

declare(strict_types=1);


namespace App\Domain\Shared\Bus;

use Illuminate\Support\Facades\Log;

/** Dev-only transport: lets the whole Laravel side run before NATS wiring exists (task W-004). */
final class LogBusTransport implements BusTransport
{
    public function publish(string $subject, string $body, array $headers): void
    {
        Log::info('bus.publish', ['subject' => $subject, 'headers' => $headers, 'bytes' => strlen($body)]);
    }
}
