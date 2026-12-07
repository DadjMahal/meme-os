<?php

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    // Signed-in users belong in the MEME OS shell, not on the marketing page.
    if (Auth::check()) {
        return redirect('/os');
    }

    return Inertia::render('Welcome');
})->name('home');

// The starter kit redirects here after a successful login; the control plane lives under /os (task W-003).
Route::get('dashboard', function () {
    return redirect('/os');
})->middleware(['auth', 'verified'])->name('dashboard');

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
