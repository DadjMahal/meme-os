<?php

declare(strict_types=1);

namespace App\Domain\Simulations;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * S-030 — a dataset snapshot built from the event store.
 *
 * A snapshot is `sources + pools + [from_us, to_us)` over `observed_at`, written once as JSONL, and named by the
 * SHA-256 of its own bytes. Two consequences, and both are the point:
 *
 *   * the same selection twice produces the same file and therefore the same hash — a replay can be repeated;
 *   * an event that arrives *after* the snapshot has a larger `observed_at` and cannot enter it, so a run's
 *     input is frozen the moment the snapshot exists.
 *
 * The file lives in `data/local/datasets/`, one of the two roots sim-runner accepts.
 */
final class DatasetSnapshot
{
    /** Directory inside the dataset root. sim-runner reads the same path as `data/local/datasets`. */
    public const DIR = 'local/datasets';

    private function __construct(
        public readonly string $ref,
        public readonly string $hash,
        public readonly int $events,
        public readonly array $selection,
    ) {
    }

    /**
     * @param list<string>|null $sources null = every source
     * @param list<string>|null $pools   null = every pool
     */
    public static function build(?array $sources, ?array $pools, int $fromUs, int $toUs, ?string $root = null): self
    {
        if ($toUs <= $fromUs) {
            throw new RuntimeException('a snapshot needs to_us > from_us');
        }

        $query = DB::table('market_events')
            ->whereRaw('(extract(epoch from observed_at) * 1000000)::bigint >= ?', [$fromUs])
            ->whereRaw('(extract(epoch from observed_at) * 1000000)::bigint < ?', [$toUs])
            ->orderBy('observed_at')
            ->orderBy('event_id');

        if ($sources !== null && $sources !== []) {
            $query->whereIn('source_id', $sources);
        }
        if ($pools !== null && $pools !== []) {
            $query->whereIn('pool_ref', $pools);
        }

        $rows = $query->get();
        if ($rows->isEmpty()) {
            throw new RuntimeException('the selection is empty: a snapshot of nothing is not a dataset');
        }

        $lines = [];
        foreach ($rows as $row) {
            // The snapshot is a MarketEvent v1 file: sim-core reads it with the same struct it always has, so a
            // snapshot line is a re-encoded event, not the table row. Anything the store does not know is null.
            $lines[] = json_encode([
                'schema_version' => 1,
                'event_id' => (string) $row->event_id,
                'source_id' => (string) $row->source_id,
                'source_event_id' => (string) $row->source_event_id,
                'revision' => (int) $row->revision,
                'supersedes_event_id' => $row->supersedes_event_id,
                'event_type' => (string) $row->event_type,
                'finality' => (string) $row->finality,
                'chain_id' => (string) $row->chain_id,
                'chain_position' => [
                    'slot' => $row->slot === null ? null : (int) $row->slot,
                    'block_number' => $row->block_number === null ? null : (int) $row->block_number,
                    'tx_hash' => $row->tx_hash,
                    'instruction_index' => $row->instruction_index === null ? null : (int) $row->instruction_index,
                    'log_index' => $row->log_index === null ? null : (int) $row->log_index,
                ],
                'event_time_us' => self::us($row->event_time),
                'observed_at_us' => self::us($row->observed_at),
                'processed_at_us' => self::us($row->processed_at) ?? self::us($row->observed_at),
                'asset_id' => $row->asset_ref,
                'pool_id' => $row->pool_ref,
                'wallet_id' => $row->wallet_ref,
                'side' => $row->side,
                'quantity' => $row->quantity === null ? null : (string) $row->quantity,
                'quote_amount' => $row->quote_amount === null ? null : (string) $row->quote_amount,
                'fee' => $row->fee === null ? null : (string) $row->fee,
                'price' => null,
                'liquidity_snapshot' => $row->reserve_base === null && $row->reserve_quote === null && $row->pool_fee_bps === null
                    ? null
                    : [
                        'reserve_base' => $row->reserve_base === null ? null : (string) $row->reserve_base,
                        'reserve_quote' => $row->reserve_quote === null ? null : (string) $row->reserve_quote,
                        'fee_bps' => $row->pool_fee_bps === null ? null : (int) $row->pool_fee_bps,
                    ],
                'quality_flags' => $row->quality_flags === null ? [] : (array) json_decode((string) $row->quality_flags, true),
                'payload_ref' => $row->payload_ref,
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }

        $body = implode("\n", $lines) . "\n";
        $hash = hash('sha256', $body);

        // The snapshot directory is mounted, so it is configured rather than derived from the app path.
        $root ??= (string) (config('memeos.dataset_root') ?: base_path('../../data'));
        $dir = rtrim($root, '/') . '/' . self::DIR;
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException("cannot create {$dir}");
        }

        $file = $dir . '/' . $hash . '.jsonl';
        if (! is_file($file)) {
            // Write-then-rename: a snapshot is never observed half-written.
            $tmp = $file . '.tmp' . getmypid();
            if (file_put_contents($tmp, $body) === false) {
                throw new RuntimeException("cannot write {$tmp}");
            }
            rename($tmp, $file);
        }

        $manifest = $dir . '/' . $hash . '.json';
        if (! is_file($manifest)) {
            file_put_contents($manifest, json_encode([
                'hash' => $hash,
                'ref' => 'data/' . self::DIR . '/' . $hash . '.jsonl',
                'events' => count($lines),
                'sources' => $sources,
                'pools' => $pools,
                'from_us' => $fromUs,
                'to_us' => $toUs,
                'content_hash' => $hash,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        }

        return new self('data/' . self::DIR . '/' . $hash . '.jsonl', $hash, count($lines), [
            'sources' => $sources,
            'pools' => $pools,
            'from_us' => $fromUs,
            'to_us' => $toUs,
        ]);
    }

    /** Timestamp column -> microseconds since the epoch, the unit the event schema uses. */
    private static function us(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        return (int) round(((float) strtotime((string) $value . ' UTC')) * 1_000_000);
    }

    /** The hash a run must send with the reference: sim-runner recomputes it and refuses a mismatch. */
    public function fingerprint(): string
    {
        return $this->hash;
    }
}
