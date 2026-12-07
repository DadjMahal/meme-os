<?php

declare(strict_types=1);


namespace App\Domain\Simulations\Models;

use App\Domain\Simulations\SimulationMode;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property SimulationMode $mode
 * @property string $status
 * @property array<string,mixed> $config
 * @property string|null $result_hash
 */
final class SimulationRun extends Model
{
    use HasUuids;

    protected $table = 'simulation_runs';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'mode' => SimulationMode::class,
            'config' => 'array',
            'budget_grid' => 'array',
            'summary' => 'array',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }
}
