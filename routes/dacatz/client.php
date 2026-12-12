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
});
