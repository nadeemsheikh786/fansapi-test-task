<?php

use App\Http\Controllers\FakeUpstreamController;
use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect('/profiles'));

Route::get('/profiles', [ProfileController::class, 'index'])->name('profiles.index');
Route::get('/profiles/{profile}', [ProfileController::class, 'show'])->name('profiles.show');

// The local stand-in for the upstream. It never exists outside local runs.
if (app()->environment(['local', 'testing'])) {
    Route::get('/_upstream/profiles/{username}', [FakeUpstreamController::class, 'show']);
}
