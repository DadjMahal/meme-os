<?php

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// Sprint 04 (W-200, ADR-0029): the product starts at the door, not at the starter kit's marketing page.
// A guest is sent to the MEME OS login; a signed-in user to the shell. There is no page in between.
Route::get('/', function () {
    return Auth::check() ? redirect('/os') : redirect('/login');
})->name('home');

// The starter kit redirects here after a successful login; the control plane lives under /os (task W-003).
Route::get('dashboard', function () {
    return redirect('/os');
})->middleware(['auth', 'verified'])->name('dashboard');

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
