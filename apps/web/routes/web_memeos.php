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
    Route::get('/', fn () => Inertia::render('memeos/Section', ['sectionKey' => 'dashboard']))->name('memeos.home');
    Route::get('/progress', fn () => Inertia::render('memeos/Progress'))->name('memeos.progress');
    Route::get('/{section}', function (string $section, ResourceRegistry $registry) {
        abort_unless($registry->hasSection($section), 404);

        return Inertia::render('memeos/Section', ['sectionKey' => $section]);
    })->where('section', '[a-z\-]+')->name('memeos.section');
});
