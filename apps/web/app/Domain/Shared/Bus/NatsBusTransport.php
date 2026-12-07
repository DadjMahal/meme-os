<?php

declare(strict_types=1);

namespace App\Domain\Shared\Bus;

use RuntimeException;

/**
 * Task W-004: publish to NATS JetStream and return only after the broker durably accepted the message.
 *
 * Why a small client instead of a package: the relay needs exactly three things - a TCP connection,
 * a PUB with headers and a synchronous ack on a reply inbox. `basis-company/nats` (and the other PHP
 * clients) either wrap this in promises or do not expose per-message ack with headers, so this class
 * speaks the NATS wire protocol directly (headers + no_responders, protocol 1).
 *
 * Delivery semantics (AGENTS.md P-6, ADR-0004):
 *  - the caller passes `Nats-Msg-Id` (the outbox message id) so JetStream de-duplicates retries;
 *  - any failure (connect, write, timeout, error ack) throws, so `bus:relay` keeps the row pending.
 */
final class NatsBusTransport implements BusTransport
{
    /** @var resource|null */
    private $socket = null;

    public function __construct(
        private readonly string $url,
        private readonly float $timeoutSeconds = 2.0,
        private readonly string $clientName = 'memeos-web',
    ) {
    }

    public function publish(string $subject, string $body, array $headers): void
    {
        $socket = $this->connect();
        try {
            $inbox = '_INBOX.' . bin2hex(random_bytes(9));
            $this->write($socket, 'SUB ' . $inbox . ' 1');
            $this->write($socket, $this->buildPublish($subject, $inbox, $body, $headers));
            $this->write($socket, 'PING');
            $this->drain($socket);

            $ack = $this->awaitAck($socket, $inbox);
            if (isset($ack['error'])) {
                throw new RuntimeException('JetStream rejected the message: ' . $this->describeError($ack));
            }
            if (! isset($ack['stream'], $ack['seq'])) {
                throw new RuntimeException('JetStream ack did not confirm the message: ' . json_encode($ack));
            }
        } finally {
            $this->close($socket);
        }
    }

    /** @return resource */
    private function connect()
    {
        $parts = parse_url($this->url);
        if ($parts === false || ! isset($parts['host'])) {
            throw new RuntimeException("NATS_URL is not a valid url: {$this->url}");
        }
        $host = $parts['host'];
        $port = (int) ($parts['port'] ?? 4222);

        $socket = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, $this->timeoutSeconds);
        if ($socket === false) {
            throw new RuntimeException("NATS unreachable at {$host}:{$port} ({$errstr})");
        }
        stream_set_timeout($socket, (int) ceil($this->timeoutSeconds));

        $info = $this->readLine($socket);
        if (! str_starts_with((string) $info, 'INFO ')) {
            $this->close($socket);

            throw new RuntimeException('Unexpected NATS greeting: ' . substr((string) $info, 0, 120));
        }

        $connect = [
            'verbose' => false,
            'pedantic' => false,
            'tls_required' => false,
            'name' => $this->clientName,
            'lang' => 'php',
            'version' => '1.0',
            'protocol' => 1,
            'headers' => true,
            'no_responders' => true,
            'echo' => true,
        ];
        $this->write($socket, 'CONNECT ' . json_encode($connect, JSON_THROW_ON_ERROR));

        return $socket;
    }

    /**
     * @param resource $socket
     */
    private function write($socket, string $payload): void
    {
        $written = @fwrite($socket, $payload . "\r\n");
        if ($written === false || $written === 0) {
            throw new RuntimeException('NATS write failed (connection closed)');
        }
    }

    /**
     * @param array<string,string> $headers
     */
    private function buildPublish(string $subject, string $inbox, string $body, array $headers): string
    {
        $headerBlock = "NATS/1.0\r\n";
        foreach ($headers as $name => $value) {
            // Header values must not contain CR/LF (NATS framing).
            $headerBlock .= $name . ': ' . str_replace(["\r", "\n"], ' ', $value) . "\r\n";
        }
        $headerBlock .= "\r\n";

        $total = strlen($headerBlock) + strlen($body);

        return 'PUB ' . $subject . ' ' . $inbox . ' ' . $total . "\r\n" . $headerBlock . $body;
    }

    /**
     * Reads everything that is already available (INFO/PING/PONG/old MSGs) without blocking.
     *
     * @param resource $socket
     */
    private function drain($socket): void
    {
        while (true) {
            $read = [$socket];
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, 0, 0);
            if ($ready === false || $ready === 0) {
                return;
            }
            $line = fgets($socket);
            if ($line === false) {
                return;
            }
            if (str_starts_with($line, 'PING')) {
                $this->write($socket, 'PONG');
            }
        }
    }

    /**
     * Waits for the MSG on our inbox and returns the decoded JetStream ack.
     *
     * @param resource $socket
     * @return array<string,mixed>
     */
    private function awaitAck($socket, string $inbox): array
    {
        $deadline = microtime(true) + $this->timeoutSeconds;

        while (microtime(true) < $deadline) {
            $line = $this->readLine($socket);
            if ($line === null) {
                throw new RuntimeException('Timed out waiting for the JetStream ack');
            }
            $line = rtrim($line, "\r\n");

            if ($line === '' || str_starts_with($line, 'INFO') || str_starts_with($line, '+OK')) {
                continue;
            }
            if (str_starts_with($line, 'PING')) {
                $this->write($socket, 'PONG');

                continue;
            }
            if (str_starts_with($line, '-ERR')) {
                throw new RuntimeException('NATS error: ' . substr($line, 5, 200));
            }
            if (str_starts_with($line, 'MSG ')) {
                $fields = preg_split('/\s+/', $line);
                $size = (int) end($fields);
                $payload = $this->readBytes($socket, $size + 2); // payload + CRLF
                if ($payload === null) {
                    throw new RuntimeException('NATS closed the connection while sending the ack');
                }
                $ack = substr($payload, 0, $size);
                if (str_contains($fields[1] ?? '', $inbox)) {
                    $decoded = json_decode($ack, true);

                    return is_array($decoded) ? $decoded : ['raw' => $ack];
                }

                continue;
            }
        }

        throw new RuntimeException('Timed out waiting for the JetStream ack');
    }

    /**
     * @param resource $socket
     */
    private function readLine($socket): ?string
    {
        $line = @fgets($socket);
        if ($line === false) {
            $meta = stream_get_meta_data($socket);
            if (! empty($meta['timed_out'])) {
                throw new RuntimeException('Timed out waiting for the JetStream ack');
            }

            return null;
        }

        return $line;
    }

    /**
     * @param resource $socket
     */
    private function readBytes($socket, int $length): ?string
    {
        $buffer = '';
        while (strlen($buffer) < $length) {
            $chunk = @fread($socket, $length - strlen($buffer));
            if ($chunk === false || $chunk === '') {
                return null;
            }
            $buffer .= $chunk;
        }

        return $buffer;
    }

    /**
     * @param array<string,mixed> $ack
     */
    private function describeError(array $ack): string
    {
        $error = $ack['error'] ?? [];

        return (string) ($error['code'] ?? '') . ' ' . (string) ($error['description'] ?? json_encode($ack));
    }

    /**
     * @param resource $socket
     */
    private function close($socket): void
    {
        @fclose($socket);
    }
}
