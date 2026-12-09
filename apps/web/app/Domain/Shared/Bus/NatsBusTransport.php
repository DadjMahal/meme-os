<?php

declare(strict_types=1);

namespace App\Domain\Shared\Bus;

use Basis\Nats\Client;
use Basis\Nats\Configuration;
use Basis\Nats\Message\Msg;
use Basis\Nats\Message\Payload;
use RuntimeException;

/**
 * Task W-034 (ADR-0014/0024, Q-12): publishing goes through the official NATS PHP client, never our own socket code.
 *
 * Contract kept from the previous implementation:
 *  - the caller passes `Nats-Msg-Id` in $headers (the outbox row id), so JetStream de-duplicates retries;
 *  - the publish waits for the JetStream ack and confirms `stream` + `seq`;
 *  - any failure (connect, timeout, error ack) throws, so `bus:relay` keeps the row pending.
 *
 * The library has no JetStream wrapper, so the ack is obtained the core-NATS way: publish to the subject with a
 * reply inbox and read the single ack JSON. Headers go out as HPUB via `Message\Payload` (that is what the
 * library's `Publish::render()` checks), which is exactly the capability that was missing before.
 */
final class NatsBusTransport implements BusTransport
{
    public function __construct(
        private readonly string $url,
        private readonly float $timeoutSeconds = 2.0,
        private readonly string $clientName = 'memeos-web',
    ) {
    }

    public function publish(string $subject, string $body, array $headers): void
    {
        $client = new Client($this->configuration());

        $ack = null;
        $ackError = null;

        try {
            $client->request(
                $subject,
                new Payload($body, $this->normaliseHeaders($headers)),
                function (Msg|Payload $msg) use (&$ack, &$ackError): void {
                    $payload = $msg instanceof Msg ? $msg->payload : $msg;
                    $raw = $payload->body ?? '';
                    $decoded = json_decode($raw, true);
                    if (! is_array($decoded)) {
                        $ackError = 'JetStream ack was not JSON: ' . substr($raw, 0, 200);

                        return;
                    }
                    $ack = $decoded;
                },
            );
        } catch (RuntimeException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new RuntimeException('NATS unreachable: ' . $e->getMessage(), 0, $e);
        } finally {
            try {
                $client->disconnect();
            } catch (\Throwable) {
                // the socket is throw-away; the ack (or its absence) already decided the outcome
            }
        }

        if ($ackError !== null) {
            throw new RuntimeException($ackError);
        }
        if ($ack === null) {
            throw new RuntimeException(sprintf('JetStream did not acknowledge the message within %.1fs', $this->timeoutSeconds));
        }
        if (isset($ack['error'])) {
            throw new RuntimeException('JetStream rejected the message: ' . $this->describeError($ack));
        }
        if (! isset($ack['stream'], $ack['seq'])) {
            throw new RuntimeException('JetStream ack did not confirm the message: ' . json_encode($ack));
        }
    }

    private function configuration(): Configuration
    {
        $parts = parse_url($this->url);
        if ($parts === false || ! isset($parts['host'])) {
            throw new RuntimeException("NATS_URL is not a valid url: {$this->url}");
        }

        $configuration = new Configuration();
        $configuration->host = (string) $parts['host'];
        $configuration->port = (int) ($parts['port'] ?? 4222);
        $configuration->timeout = $this->timeoutSeconds;
        $configuration->reconnect = false;

        if (isset($parts['user'])) {
            $configuration->user = urldecode((string) $parts['user']);
            $configuration->pass = urldecode((string) ($parts['pass'] ?? ''));
        }

        return $configuration;
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    private function normaliseHeaders(array $headers): array
    {
        $out = ['Nats-Client' => $this->clientName];
        foreach ($headers as $key => $value) {
            $key = trim((string) $key);
            if ($key === '') {
                continue;
            }
            $out[$key] = str_replace(["\r", "\n"], '', (string) $value);
        }

        return $out;
    }

    private function describeError(array $ack): string
    {
        $error = $ack['error'];

        return is_array($error)
            ? (string) ($error['description'] ?? $error['code'] ?? json_encode($error))
            : (string) $error;
    }
}
