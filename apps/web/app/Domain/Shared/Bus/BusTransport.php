<?php

declare(strict_types=1);


namespace App\Domain\Shared\Bus;

interface BusTransport
{
    /**
     * Publish and return only after the broker has durably accepted the message.
     * Must throw on any failure - the relay will retry with backoff.
     *
     * @param array<string,string> $headers  always contains "Nats-Msg-Id" (broker-side dedup)
     */
    public function publish(string $subject, string $body, array $headers): void;
}
