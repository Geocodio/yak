<?php

use App\Http\Controllers\Threads\ThreadSharedFileController;
use Illuminate\Support\Facades\Route;

// Team share draws from the same per-device budget as sending a message. The web's controller answers both: view 404, file 404, publish 403 (owner only), then the body check.
Route::put('threads/{thread}/files/{sharedFile}/team-share', ThreadSharedFileController::class)
    ->middleware('throttle:app-composer')
    ->where('sharedFile', '[0-9A-Za-z]{26}')
    ->name('app.threads.shared-files.team-share');
