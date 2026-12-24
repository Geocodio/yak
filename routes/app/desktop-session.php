<?php

use App\Http\Controllers\Api\App\DesktopSessionController;
use Illuminate\Support\Facades\Route;

// The login hand-off for the web view of a Mac or a phone: mints a code that POST /desktop/session redeems.
Route::post('desktop-session', DesktopSessionController::class)->middleware('throttle:app-web-session')->name('app.desktop-session.store');
