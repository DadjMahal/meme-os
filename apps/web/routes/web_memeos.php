<?php

declare(strict_types=1);

use App\Domain\Ui\ResourceRegistry;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

/*
 | MEME OS pages (Inertia). Loaded by MemeOsServiceProvider with the "web" group, under /os so that it
 | cannot collide with the starter kit's own routes. Pages receive NO data props: every widget loads its
 | resource from /api/v1 through resources/js/memeos/data (ADR-0009) - one data path for mock and live.
 */
Route::middleware(['auth'])->prefix('os')->group(function (): void {
    // Sprint 03 (F-100): /os is the prototype's Command Center, not the old generic grid.
    Route::get('/', fn () => Inertia::render('os/CommandCenter'))->name('memeos.home');
    Route::get('/kit', fn () => Inertia::render('os/Kit'))->name('memeos.kit');
    Route::get('/market-radar', fn () => Inertia::render('os/MarketRadar'))->name('os.market-radar');
    Route::get('/tokens', fn () => Inertia::render('os/TokenDossier'))->name('os.tokens');
    Route::get('/tokens/{mint}', fn (string $mint) => Inertia::render('os/TokenDossier', ['mint' => $mint]))->name('os.token');
    Route::get('/wallets', fn () => Inertia::render('os/Wallets'))->name('os.wallets');
    Route::get('/wallets/{address}', fn (string $address) => Inertia::render('os/Wallets', ['address' => $address]))->name('os.wallet');
    Route::get('/fraud', fn () => Inertia::render('os/Fraud'))->name('os.fraud');
    Route::get('/simulation-lab', fn () => Inertia::render('os/SimulationLab'))->name('os.simulation-lab');
    Route::get('/budget-lab', fn () => Inertia::render('os/BudgetLab'))->name('os.budget-lab');
    Route::get('/strategy-lab', fn () => Inertia::render('os/StrategyLab'))->name('os.strategy-lab');
    Route::get('/analytics', fn () => Inertia::render('os/Analytics'))->name('os.analytics');
    Route::get('/ai-control', fn () => Inertia::render('os/AiControl'))->name('os.ai-control');
    Route::get('/project-studio', fn () => Inertia::render('os/ProjectStudio'))->name('os.project-studio');
    Route::get('/operations', fn () => Inertia::render('os/Operations'))->name('os.operations');
    Route::get('/progress', fn () => Inertia::render('os/Scope'))->name('os.progress');
    Route::get('/{section}', function (string $section, ResourceRegistry $registry) {
        abort_unless($registry->hasSection($section), 404);

        return Inertia::render('memeos/Section', ['sectionKey' => $section]);
    })->where('section', '[a-z\-]+')->name('memeos.section');
});
