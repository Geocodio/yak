<?php

use App\Http\Controllers\Api\App\DesktopSessionController;
use Illuminate\Support\Facades\Route;

// The login hand-off for a Mac's main window: mints a code that POST /desktop/session redeems.
Route::post('desktop-session', DesktopSessionController::class)->middleware(['device.kind:mac', 'throttle:app-web-session'])->name('app.desktop-session.store');
