<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Routing\Middleware\ValidateSignature;
use Pterodactyl\Dacatz\Http\Controllers\WakeController;

/*
| Da Catz public pages (signed links). Endpoint: /auth/dacatz
*/

Route::group(['middleware' => [ValidateSignature::class, 'extension:auto_sleep', 'throttle:10,1,dacatz-wake']], function () {
    Route::get('/wake/{server}', [WakeController::class, 'show'])->name('dacatz.wake');
    Route::post('/wake/{server}', [WakeController::class, 'wake']);
});
