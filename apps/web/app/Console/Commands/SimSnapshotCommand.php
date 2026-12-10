<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Simulations\DatasetSnapshot;
use Illuminate\Console\Command;
use Throwable;

/**
 * S-030: build a dataset snapshot from the event store and print the reference to hand to a simulation.
 *
 *   php artisan sim:snapshot --from-us=0 --to-us=1800000000 --source=synthetic:demo:20261209
 */
final class SimSnapshotCommand extends Command
{
    protected $signature = 'sim:snapshot
        {--from-us=0 : inclusive lower bound on observed_at, microseconds}
        {--to-us= : exclusive upper bound on observed_at, microseconds}
        {--source=* : restrict to these source_id values}
        {--pool=* : restrict to these pool_ref values}';

    protected $description = 'S-030: freeze a range of the event store into an immutable dataset snapshot';

    public function handle(): int
    {
        $to = $this->option('to-us');
        if ($to === null) {
            $this->error('--to-us is required: a snapshot has to end somewhere');

            return self::FAILURE;
        }

        try {
            $snapshot = DatasetSnapshot::build(
                $this->option('source') ?: null,
                $this->option('pool') ?: null,
                (int) $this->option('from-us'),
                (int) $to,
            );
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->table(['ref', 'hash', 'events'], [[$snapshot->ref, $snapshot->hash, $snapshot->events]]);
        $this->line('sim.cmd.v1.start config: {"dataset_ref":"' . $snapshot->ref . '","dataset_hash":"' . $snapshot->hash . '"}');

        return self::SUCCESS;
    }
}
