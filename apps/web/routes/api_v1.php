<?php

declare(strict_types=1);


use App\Domain\Ui\ResourceRegistry;
use App\Http\Controllers\Api\V1\AiController;
use App\Http\Controllers\Api\V1\AnalyticsController;
use App\Http\Controllers\Api\V1\BudgetController;
use App\Http\Controllers\Api\V1\OpsController;
use App\Http\Controllers\Api\V1\PerformanceController;
use App\Http\Controllers\Api\V1\ProjectController;
use App\Http\Controllers\Api\V1\SimulationController;
use App\Http\Controllers\Api\V1\StrategyController;
use App\Http\Controllers\Api\V1\IntelligenceController;
use App\Http\Controllers\Api\V1\LiveTapeController;
use App\Http\Controllers\Api\V1\MarketController;
use App\Http\Controllers\Api\V1\SystemController;
use App\Http\Controllers\Api\V1\SystemHealthController;
use App\Http\Controllers\Api\V1\UiResourceController;
use App\Http\Middleware\AssignRequestContext;
use Illuminate\Support\Facades\Route;

/*
 | Versioned REST API (spec 17.2). Loaded by MemeOsServiceProvider under /api/v1 with the "api" group.
 | Every mutation: Gate::authorize + audit record (spec 17.2 footnote).
 |
 | Frontend-first (ADR-0009): every GET consumed by a widget is a "UI resource" listed in
 | contracts/ui/v1/resources.json. While its status is `mock`, the route is generated at the bottom
 | of this file and serves the fixture. To take a resource live:
 |   1. write the real controller + route HERE (above the generated block), returning ResourceResponse::make();
 |   2. flip its status to `partial` / `live` in the registry (the generated mock route disappears);
 |   3. add it to the shape-parity test (tests/Feature/Ui, task F-006).
 */
Route::middleware(['auth:sanctum', AssignRequestContext::class])->group(function (): void {
    Route::get('/system/health', SystemHealthController::class);
    Route::get('/ui/registry', [UiResourceController::class, 'registry']);

    Route::post('/simulations', [SimulationController::class, 'store']);
    Route::get('/simulations/{simulation}', [SimulationController::class, 'show'])->whereUuid('simulation');

    // S-001: the Simulation Lab table (last 50 runs) and the one-click sample replay.
    Route::get('/simulations', [SystemController::class, 'simulations']);
    Route::post('/simulations/sample', [SystemController::class, 'startSample']);

    // W-006: heartbeats -> live system screens.
    Route::get('/system/pulse', [SystemController::class, 'pulse']);
    // D-010: the market feed's own pulse, read from market_events.
    Route::get('/market/pulse', [MarketController::class, 'pulse']);
    // D-011: the newest pools in the event store.
    Route::get('/market/pools/new', [MarketController::class, 'newPools']);
    // D-012: quoted reserves moved by each pool over the last hour of the feed.
    Route::get('/market/liquidity-changes', [MarketController::class, 'liquidityChanges']);
    // W-211: the last two mocks become live - the tape is event_store rows, the pipeline is analytics.
    Route::get('/market/tape', [LiveTapeController::class, 'tape']);
    Route::get('/candidates/pipeline', [LiveTapeController::class, 'pipeline']);
    // W-020: one row per token in the event store.
    Route::get('/market/tokens', [MarketController::class, 'tokens']);
    Route::get('/system/services', [SystemController::class, 'services']);

    // AN-002 / W-007 / W-008: live analytics, audit and operations screens.
    Route::get('/analytics/runs', [OpsController::class, 'analyticsRuns']);
    Route::get('/ops/audit-log', [OpsController::class, 'auditLog']);
    Route::get('/ops/kill-switch', [OpsController::class, 'killSwitch']);
    Route::post('/ops/ai-pause', [OpsController::class, 'aiPause']);
    // R-041: pause or start the synthetic market feed (operations.manage, audited).
    Route::post('/ops/ingestor', [OpsController::class, 'ingestorControl']);

    // Analytics plane (ADR-0010)
    Route::get('/analytics/jobs', [AnalyticsController::class, 'jobs']);
    Route::get('/analytics/jobs/{key}', [AnalyticsController::class, 'job'])->where('key', '[a-z_.]+');
    Route::get('/analytics/budgets', [AnalyticsController::class, 'budgets']);
    // AN-030: what analytics tells a person; STUB badge comes from the provider type.
    Route::get('/analytics/insights', [AnalyticsController::class, 'insights']);
    Route::post('/analytics/jobs/{key}/run', [AnalyticsController::class, 'run'])->where('key', '[a-z_.]+');
    Route::post('/analytics/jobs/{key}/pause', [AnalyticsController::class, 'pause'])->where('key', '[a-z_.]+')->name('analytics.jobs.pause');
    Route::post('/analytics/jobs/{key}/resume', [AnalyticsController::class, 'pause'])->where('key', '[a-z_.]+')->name('analytics.jobs.resume');

    // W-022: the strategy registry. Versions are append-only; there is no update path on purpose.
    Route::get('/strategies', [StrategyController::class, 'index']);
    Route::post('/strategies/{strategy}/versions', [StrategyController::class, 'storeVersion']);
    Route::get('/strategies/experiments', [StrategyController::class, 'experiments']);

    // Block P: Project Studio (PJ-001, PJ-002). A notebook, not a launcher: nothing here touches a chain.
    Route::get('/projects', [ProjectController::class, 'index']);
    Route::post('/projects', [ProjectController::class, 'store']);
    Route::patch('/projects/{project}', [ProjectController::class, 'update']);
    Route::get('/projects/{project}/launch-checklist', [ProjectController::class, 'checklist']);
    Route::patch('/projects/{project}/checklist/{item}', [ProjectController::class, 'updateChecklistItem']);

    // Block L: the Budget Lab reads the same runs at several order sizes (S-020, S-021, S-022).
    Route::get('/budget/ladder', [BudgetController::class, 'ladder']);
    Route::get('/budget/return-chart', [BudgetController::class, 'returnChart']);
    Route::get('/budget/cost-breakdown', [BudgetController::class, 'costBreakdown']);

    // Block A: the AI Control Center (A-003, A-004, A-005, A-006).
    Route::get('/ai/models', [AiController::class, 'models']);
    Route::get('/ai/task-routes', [AiController::class, 'taskRoutes']);
    Route::put('/ai/task-routes/{task_key}', [AiController::class, 'updateRoute'])->where('task_key', '[a-z_.]+');
    Route::post('/ai/providers/{provider}/test', [AiController::class, 'testProvider']);
    Route::get('/ai/usage', [AiController::class, 'usage']);

    // ---- generated: dummy-data routes for every resource that is still `mock` in the registry ----
    foreach (app(ResourceRegistry::class)->mockResources() as $key => $resource) {
        Route::get($resource['path'], [UiResourceController::class, 'mock'])->defaults('resourceKey', $key)->name('mock.' . $key);
    }
    // Block N (ADR-0018/ADR-0019): analytics read from an_* — the research worker is the only writer.
    // The paths here are the registry's paths (`contracts/ui/v1/resources.json`), so the contract test and the
    // browser call the same URL.
    Route::get('/wallets', [IntelligenceController::class, 'walletRanking']);
    Route::get('/wallets/{wallet}/profile', [IntelligenceController::class, 'walletProfile']);
    Route::get('/wallets/{wallet}/equity-curve', [IntelligenceController::class, 'walletEquity']);
    Route::get('/wallets/{wallet}/hold-times', [IntelligenceController::class, 'walletHoldTime']);
    Route::get('/tokens/{token}/dossier', [IntelligenceController::class, 'tokenDossier']);
    Route::get('/tokens/{token}/subscores', [IntelligenceController::class, 'tokenSubscores']);
    Route::get('/tokens/{token}/timeline', [IntelligenceController::class, 'tokenTimeline']);
    Route::get('/fraud/clusters', [IntelligenceController::class, 'fraudClusters']);
    // AN-031: cases are alerts tied to a cluster the clusters table still holds.
    Route::get('/fraud/cases', [IntelligenceController::class, 'fraudCases']);
    Route::get('/market/candidates', [IntelligenceController::class, 'candidates']);
    Route::get('/risk/alerts', [IntelligenceController::class, 'riskAlerts']);

    // Block M: what the paper runs actually did (S-010, S-011, S-012), read from simulation_runs + paper_*.
    Route::get('/performance/summary', [PerformanceController::class, 'summary']);
    Route::get('/simulations/{simulation}/latency-curve', [PerformanceController::class, 'latencyCurve']);
    Route::get('/simulations/{simulation}/comparison', [PerformanceController::class, 'comparison']);

});
