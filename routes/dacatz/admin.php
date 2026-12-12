<?php

use Illuminate\Support\Facades\Route;
use Pterodactyl\Dacatz\Http\Controllers\Admin;

/*
| Da Catz admin pages. Endpoint: /admin/dacatz
*/

Route::get('/extensions', [Admin\ExtensionsController::class, 'index'])->name('admin.dacatz.extensions');
Route::patch('/extensions', [Admin\ExtensionsController::class, 'update']);

Route::get('/box-guard', [Admin\BoxGuardController::class, 'index'])->name('admin.dacatz.box-guard');
Route::patch('/box-guard', [Admin\BoxGuardController::class, 'update']);

Route::get('/cord', [Admin\CordController::class, 'index'])->name('admin.dacatz.cord');
Route::patch('/cord', [Admin\CordController::class, 'update']);

Route::get('/optimize', [Admin\OptimizeController::class, 'index'])->name('admin.dacatz.optimize');
Route::patch('/optimize', [Admin\OptimizeController::class, 'update']);

Route::get('/sleep', [Admin\SleepController::class, 'index'])->name('admin.dacatz.sleep');
Route::patch('/sleep', [Admin\SleepController::class, 'update']);

// Wake on join (doorbell), under Auto-sleep.
Route::get('/sleep/doorbell', [Admin\DoorbellController::class, 'index'])->name('admin.dacatz.doorbell');
Route::patch('/sleep/doorbell', [Admin\DoorbellController::class, 'update']);
Route::post('/sleep/doorbell/nodes/{node:id}/token', [Admin\DoorbellController::class, 'token'])->name('admin.dacatz.doorbell.token');
Route::delete('/sleep/doorbell/nodes/{node:id}', [Admin\DoorbellController::class, 'destroy'])->name('admin.dacatz.doorbell.destroy');
Route::post('/sleep/doorbell/paused/{row}', [Admin\DoorbellController::class, 'unpause'])->name('admin.dacatz.doorbell.unpause');
