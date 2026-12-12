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
