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
});
