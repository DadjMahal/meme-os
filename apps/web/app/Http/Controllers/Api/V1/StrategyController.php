<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Audit\AuditLogger;
use App\Domain\Shared\RequestContext;
use App\Domain\Simulations\Money;
use App\Domain\Ui\ResourceRegistry;
use App\Http\Support\ResourceResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * W-022 — the strategy registry, read and appended to.
 *
 * A strategy version is IMMUTABLE once written (spec 10.1): the table has no updated_at, and this controller has
 * no update path. "Changing" a strategy means creating version N+1, which is what `POST /strategies/{id}/versions`
 * does — and the config hash proves that two versions with the same config are the same version, so re-posting an
 * identical config returns the existing row instead of a duplicate.
 */
final class StrategyController
{
    /**
     * `strategies.list` — one row per strategy, at its newest version.
     *
     * The newest version is picked by version number, not by `created_at`, because a version is created once and
     * the number is the ordering the audit trail uses.
     */
    public function index(ResourceRegistry $registry): JsonResponse
    {
        Gate::authorize('simulations.view');

        $strategies = DB::table('strategies as s')
            ->leftJoin('strategy_versions as v', function ($join): void {
                $join->on('v.strategy_id', '=', 's.id')
                    ->whereRaw('v.version = (select max(version) from strategy_versions where strategy_id = s.id)');
            })
            ->orderBy('s.key')
            ->select([
                's.key',
                's.name',
                's.class',
                'v.version',
                'v.stage',
                'v.created_at as version_created_at',
                's.updated_at',
            ])
            ->get();

        $rows = $strategies->map(static fn ($row): array => [
            'strategy' => (string) $row->name,
            'version' => $row->version === null ? null : 'v' . $row->version,
            'stage' => $row->stage === null ? null : (string) $row->stage,
            'class' => (string) $row->class,
            'updated' => $row->version_created_at === null
                ? null
                : substr((string) $row->version_created_at, 0, 10) . 'T' . substr((string) $row->version_created_at, 11, 8) . 'Z',
        ])->all();

        return ResourceResponse::make(
            $registry,
            'strategies.list',
            [
                'columns' => [
                    ['key' => 'strategy', 'label' => 'Strategy', 'align' => 'left'],
                    ['key' => 'version', 'label' => 'Version', 'align' => 'left'],
                    ['key' => 'stage', 'label' => 'Stage', 'align' => 'left'],
                    ['key' => 'class', 'label' => 'Class', 'align' => 'left'],
                    ['key' => 'updated', 'label' => 'Updated', 'align' => 'left'],
                ],
                'rows' => $rows,
            ],
            null,
            null,
            $strategies->isEmpty() ? 'no strategies have been created yet' : 'newest version of every strategy',
            'synthetic',
        );
    }

    /**
     * `strategies.experiments` (S-023) — runs grouped into experiments.
     *
     * An experiment is what the Sprint-02 rule calls it: runs on one snapshot with one strategy and one fill/latency
     * config that differ only in the budget. That is the same grouping the Budget Lab uses, so the two screens cannot
     * disagree about what belongs together. The gate column is derived, not stored: `pass` when the family has a run
     * that made money, `fail` when every run lost, and null while nothing has filled (an experiment with no fills has
     * no verdict).
     */
    public function experiments(ResourceRegistry $registry): JsonResponse
    {
        Gate::authorize('simulations.view');

        $runs = DB::table('simulation_runs')
            ->where('status', 'completed')
            ->whereNotNull('summary')
            ->orderBy('created_at')
            ->get();

        $groups = [];
        foreach ($runs as $run) {
            $config = (array) json_decode((string) $run->config, true);
            $groups[$this->experimentKey($config, (string) $run->dataset_ref)][] = $run;
        }

        $rows = [];
        foreach ($groups as $key => $members) {
            $latest = $members[count($members) - 1];
            $config = (array) json_decode((string) $latest->config, true);
            $best = null;
            $filled = 0;

            foreach ($members as $member) {
                $summary = $member->summary === null ? [] : (array) json_decode((string) $member->summary, true);
                $memberConfig = (array) json_decode((string) $member->config, true);
                $filled += (int) (((array) ($summary['counters'] ?? []))['filled'] ?? 0);
                $start = (string) ($memberConfig['start_cash_quote'] ?? '0');
                $final = isset($summary['final_cash_quote']) ? (string) $summary['final_cash_quote'] : null;
                if ($final === null || $start === '0') {
                    continue;
                }
                $pnl = bcsub($final, $start, 0);
                if ($best === null || bccomp($pnl, $best, 0) > 0) {
                    $best = $pnl;
                }
            }

            $rows[] = [
                'experiment' => 'exp:' . substr($key, 0, 12),
                'strategy' => (string) ($config['strategy']['kind'] ?? 'unknown')
                    . (isset($config['strategy']['wallet_id']) ? ' · ' . $config['strategy']['wallet_id'] : ''),
                'stage' => (string) $latest->mode,
                'net_pnl_sol' => $best === null ? null : Money::sol($best),
                'gate' => $filled === 0 ? null : (bccomp((string) $best, '0', 0) > 0 ? 'pass' : 'fail'),
            ];
        }

        usort($rows, static fn (array $a, array $b): int => strcmp($a['experiment'], $b['experiment']));

        return ResourceResponse::make(
            $registry,
            'strategies.experiments',
            [
                'columns' => [
                    ['key' => 'experiment', 'label' => 'Experiment', 'align' => 'left'],
                    ['key' => 'strategy', 'label' => 'Strategy', 'align' => 'left'],
                    ['key' => 'stage', 'label' => 'Stage', 'align' => 'left'],
                    ['key' => 'net_pnl_sol', 'label' => 'Net P&L, SOL', 'align' => 'right'],
                    ['key' => 'gate', 'label' => 'Gate', 'align' => 'left'],
                ],
                'rows' => $rows,
            ],
            null,
            null,
            $rows === [] ? 'no completed runs yet' : 'one row per snapshot + strategy + config group; P&L is the best budget of the group',
            'synthetic',
        );
    }

    /**
     * Everything that makes two runs one experiment: snapshot excluded (a group is per snapshot, not across), the
     * order size excluded (that is the knob), latency kept.
     *
     * @param array<string,mixed> $config
     */
    private function experimentKey(array $config, string $datasetRef): string
    {
        unset($config['run_id'], $config['dataset_hash'], $config['strategy']['order_size_quote']);

        // The snapshot comes from the row, not only from the config blob: a run whose stored config predates that
        // field must not be grouped with a different snapshot just because the blob does not carry it.
        return hash('sha256', $datasetRef . '|' . json_encode($this->canonical($config)));
    }

    /**
     * `POST /strategies/{strategy}/versions` — append one immutable version.
     *
     * The body is the whole version: config plus the four side maps the table keeps. A version that already exists
     * with the same `config_hash` is returned as it is (idempotent, and it keeps the audit trail honest); a
     * different config gets the next number.
     */
    public function storeVersion(
        Request $request,
        string $strategy,
        AuditLogger $audit,
        RequestContext $ctx,
    ): JsonResponse {
        Gate::authorize('strategies.edit');

        $data = $request->validate([
            'config' => ['required', 'array'],
            'universe' => ['sometimes', 'array'],
            'risk_limits' => ['sometimes', 'array'],
            'execution_profile' => ['sometimes', 'array'],
            'data_versions' => ['sometimes', 'array'],
            'code_ref' => ['nullable', 'string', 'max:128'],
            'stage' => ['sometimes', 'string', 'in:research,replay,paper,stress,shadow,live_approved'],
        ]);

        $strategyId = $this->resolveStrategyId($strategy);
        $hash = hash('sha256', json_encode($this->canonical($data['config'])));

        return DB::transaction(function () use ($strategyId, $data, $hash, $audit, $ctx, $request): JsonResponse {
            $existing = DB::table('strategy_versions')
                ->where('strategy_id', $strategyId)
                ->where('config_hash', $hash)
                ->first();

            if ($existing !== null) {
                // Same config, same version: appending a second identical row would make the history lie.
                return response()->json(['data' => $this->presentVersion($existing)], 200);
            }

            $next = (int) DB::table('strategy_versions')->where('strategy_id', $strategyId)->max('version') + 1;
            $id = (string) \Illuminate\Support\Str::uuid();

            DB::table('strategy_versions')->insert([
                'id' => $id,
                'strategy_id' => $strategyId,
                'version' => $next,
                'config' => json_encode($data['config'], JSON_THROW_ON_ERROR),
                'universe' => json_encode($data['universe'] ?? [], JSON_THROW_ON_ERROR),
                'risk_limits' => json_encode($data['risk_limits'] ?? [], JSON_THROW_ON_ERROR),
                'execution_profile' => json_encode($data['execution_profile'] ?? [], JSON_THROW_ON_ERROR),
                'data_versions' => json_encode($data['data_versions'] ?? [], JSON_THROW_ON_ERROR),
                'code_ref' => $data['code_ref'] ?? null,
                'config_hash' => $hash,
                'stage' => $data['stage'] ?? 'research',
                'created_by' => (int) $request->user()->getAuthIdentifier(),
            ]);

            $audit->record('strategy.version_created', 'strategy_version', $id, null, [
                'strategy_id' => $strategyId,
                'version' => $next,
                'config_hash' => $hash,
                'stage' => $data['stage'] ?? 'research',
                'correlation_id' => $ctx->correlationId,
            ]);

            $row = DB::table('strategy_versions')->where('id', $id)->first();

            return response()->json(['data' => $this->presentVersion($row)], 201);
        });
    }

    /**
     * Accept the uuid or the strategy key: both are stable and both appear in links. The uuid check happens
     * before the query, because handing a non-uuid string to a `uuid` column raises 22P02 and turns a typo into
     * a 500 instead of a 404.
     */
    private function resolveStrategyId(string $strategy): string
    {
        $isUuid = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $strategy) === 1;

        $id = $isUuid
            ? DB::table('strategies')->where('id', $strategy)->value('id')
            : DB::table('strategies')->where('key', $strategy)->value('id');

        abort_if($id === null, 404, 'Unknown strategy');

        return (string) $id;
    }

    /** @return array<string,mixed> */
    private function presentVersion(object $row): array
    {
        return [
            'id' => (string) $row->id,
            'strategy_id' => (string) $row->strategy_id,
            'version' => (int) $row->version,
            'stage' => (string) $row->stage,
            'config_hash' => (string) $row->config_hash,
            'code_ref' => $row->code_ref === null ? null : (string) $row->code_ref,
            'created_at' => $row->created_at === null ? null : (string) $row->created_at,
        ];
    }

    /**
     * The same JSON for the same config whatever the key order, so the hash identifies the content.
     *
     * @param array<string,mixed> $value
     * @return array<string,mixed>
     */
    private function canonical(array $value): array
    {
        ksort($value);
        foreach ($value as $k => $v) {
            if (is_array($v)) {
                $value[$k] = $this->canonical($v);
            }
        }

        return $value;
    }
}
