<?php

declare(strict_types=1);

namespace App\Domain\Shared\Bus;

use Basis\Nats\Client;
use Basis\Nats\Configuration;
use Basis\Nats\Message\Msg;
use Basis\Nats\Queue;
use RuntimeException;

/**
 * Task W-035 (ADR-0022, ADR-0026): the ONLY way Laravel reads from JetStream.
 *
 * LEAD CODE, written without a PHP interpreter against the public API of basis-company/nats
 * (Stream::getConsumer, Consumer::getQueue, Queue::fetchAll, Msg::ack/nack/term). Check the method names
 * marked "verify" in vendor/ and fix only what PHP rejects.
 *
 * Why this exists: the previous bus:consume spoke the wire protocol by hand and only understood
 * `MSG <subject> <sid> [reply] <bytes>`. A message that carries headers arrives as
 * `HMSG <subject> <sid> <reply> <header bytes> <total bytes>`; since sim-runner publishes through async-nats
 * with `Nats-Msg-Id`, every simulation event has headers, was never parsed, never applied and never acked
 * (lead review Z-8: num_ack_pending grows, runs stay `queued`). The official client parses both forms.
 */
final class JetStreamPuller
{
    private ?Client $client = null;

    /** @var array<string, Queue> */
    private array $queues = [];

    public function __construct(
        private readonly string $url,
        private readonly string $clientName = 'memeos-bus-consumer',
        private readonly float $timeoutSeconds = 5.0,
    ) {
    }

    /**
     * Up to $batch messages that are waiting for this durable consumer; [] when nothing arrived in time.
     * The consumer itself is created by nats-init from contracts/nats/consumers.json - services only join.
     *
     * @return list<Msg>
     */
    public function fetch(string $stream, string $durable, int $batch = 16, float $waitSeconds = 1.0): array
    {
        $key = $stream . '/' . $durable;

        if (! isset($this->queues[$key])) {
            $consumer = $this->client()->getApi()->getStream($stream)->getConsumer($durable);
            if (! $consumer->exists()) {
                throw new RuntimeException("JetStream consumer {$key} does not exist (run `make nats-init`)");
            }
            $consumer->setBatching($batch);        // verify: Consumer::setBatching(int)
            $consumer->setExpires($waitSeconds);   // verify: Consumer::setExpires(float seconds)
            $queue = $consumer->getQueue();        // never ->create(): the contract file owns the configuration
            $queue->setTimeout($waitSeconds + 0.5);
            $this->queues[$key] = $queue;
        }

        $messages = $this->queues[$key]->fetchAll($batch);

        // Pull status replies (404 no messages, 408 request timeout) come back on the same inbox with no ack
        // subject. Only real stream messages can be acknowledged, so only they are returned.
        return array_values(array_filter(
            $messages,
            static fn (Msg $m): bool => str_starts_with((string) $m->replyTo, '$JS.ACK.'),
        ));
    }

    /** Telemetry only (ADR-0014 п.1): a core subscription, losing a heartbeat is acceptable. */
    public function onTelemetry(string $subject, callable $handler): void
    {
        $this->client()->subscribe($subject, static function ($payload) use ($handler): void {
            $handler((string) ($payload->subject ?? ''), (string) ($payload->body ?? $payload));
        });
    }

    /**
     * How many times JetStream has delivered this message, read from the ack subject:
     *   $JS.ACK.<stream>.<consumer>.<delivered>.<sseq>.<cseq>.<ts>.<pending>                       (9 tokens)
     *   $JS.ACK.<domain>.<account>.<stream>.<consumer>.<delivered>.<sseq>.<cseq>.<ts>.<pending>... (11+)
     */
    public static function deliveryCount(Msg $message): int
    {
        $tokens = explode('.', (string) $message->replyTo);
        $index = count($tokens) >= 11 ? 6 : 4;

        return isset($tokens[$index]) && ctype_digit($tokens[$index]) ? (int) $tokens[$index] : 1;
    }

    /** Drop the connection; the next fetch() reconnects. State lives in JetStream and in the inbox table. */
    public function reset(): void
    {
        try {
            $this->client?->disconnect();
        } catch (\Throwable) {
            // the socket is being thrown away
        }
        $this->client = null;
        $this->queues = [];
    }

    private function client(): Client
    {
        if ($this->client !== null) {
            return $this->client;
        }

        $parts = parse_url($this->url);
        if ($parts === false || ! isset($parts['host'])) {
            throw new RuntimeException("NATS_URL is not a valid url: {$this->url}");
        }

        // Same construction as NatsBusTransport::configuration() - keep the two in one place if you refactor.
        $configuration = new Configuration();
        $configuration->host = (string) $parts['host'];
        $configuration->port = (int) ($parts['port'] ?? 4222);
        $configuration->timeout = $this->timeoutSeconds;
        if (isset($parts['user'])) {
            $configuration->user = urldecode((string) $parts['user']);
            $configuration->pass = urldecode((string) ($parts['pass'] ?? ''));
        }

        $this->client = new Client($configuration);
        $this->client->setName($this->clientName);

        return $this->client;
    }
}
