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
