<?php

use Illuminate\Support\Facades\Route;
use Pterodactyl\Dacatz\Http\Controllers\Client;
use Pterodactyl\Http\Middleware\Activity\ServerSubject;
use Pterodactyl\Http\Middleware\Api\Client\Server\ResourceBelongsToServer;
use Pterodactyl\Http\Middleware\Api\Client\Server\AuthenticateServerAccess;

/*
| Da Catz client API. Endpoint: /api/client (same middleware as routes/api-client.php)
*/

Route::group([
    'prefix' => '/servers/{server}/dacatz',
    'middleware' => [ServerSubject::class, AuthenticateServerAccess::class, ResourceBelongsToServer::class],
], function () {
    // How much of the node's machine is left (box guard), for the resize dialog.
    Route::get('/box', [Client\BoxController::class, 'server'])->middleware(['extension:box_guard', 'throttle:30,1,dacatz-box']);

    // Cord: Minecraft <-> Discord chat bridge (Simple Discord Link).
    Route::group(['prefix' => '/cord', 'middleware' => 'extension:cord'], function () {
        Route::get('/', [Client\CordController::class, 'show']);
        Route::put('/', [Client\CordController::class, 'update'])->middleware('throttle:10,1,dacatz-cord');
    });

    // Auto-optimize: per-server toggle, re-run, undo, dismiss the rollback notice.
    Route::group(['prefix' => '/optimize', 'middleware' => 'extension:auto_optimize'], function () {
        Route::get('/', [Client\OptimizeController::class, 'show']);
        Route::put('/', [Client\OptimizeController::class, 'update']);
        Route::post('/run', [Client\OptimizeController::class, 'run'])->middleware('throttle:5,1,dacatz-optimize');
        Route::post('/undo', [Client\OptimizeController::class, 'undo'])->middleware('throttle:5,1,dacatz-optimize');
        Route::post('/dismiss', [Client\OptimizeController::class, 'dismiss']);
    });

    // Auto-sleep: follow the plan / on / off and after how long.
    Route::group(['prefix' => '/sleep', 'middleware' => 'extension:auto_sleep'], function () {
        Route::get('/', [Client\SleepController::class, 'show']);
        Route::put('/', [Client\SleepController::class, 'update'])->middleware('throttle:10,1,dacatz-sleep');
    });
});
