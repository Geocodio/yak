<?php

use App\Http\Controllers\Threads\SandboxWarmupController;
use Illuminate\Support\Facades\Route;

Route::middleware('throttle:60,1')->group(function (): void {
    Route::post('sandbox-warmups', [SandboxWarmupController::class, 'store'])->name('app.sandbox-warmups.store');
    Route::post('sandbox-warmups/release', [SandboxWarmupController::class, 'release'])->name('app.sandbox-warmups.release');
});
