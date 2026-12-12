<?php

use Illuminate\Support\Facades\Route;
use Pterodactyl\Dacatz\Http\Controllers\Remote\DoorbellController;

/*
| Node API for the doorbell daemon. Endpoint: /api/remote/dacatz/doorbell
| Auth: the node's doorbell token (Bearer).
*/

Route::get('/servers', [DoorbellController::class, 'servers']);
Route::post('/wake', [DoorbellController::class, 'wake']);
Route::get('/download/{arch}', [DoorbellController::class, 'download'])->where('arch', 'amd64|arm64');
