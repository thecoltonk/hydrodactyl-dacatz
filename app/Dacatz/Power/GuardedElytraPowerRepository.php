<?php

namespace Pterodactyl\Dacatz\Power;

use Psr\Http\Message\ResponseInterface;
use Pterodactyl\Repositories\Elytra\DaemonPowerRepository;

/**
 * Elytra power actions with the Da Catz start checks in front.
 */
class GuardedElytraPowerRepository extends DaemonPowerRepository
{
    public function send(string $action): ResponseInterface
    {
        if (!isset($this->server)) {
            return parent::send($action);
        }
        $guard = $this->app->make(StartGuard::class);
        $guard->beforeSignal($this->server, $action);
        $response = parent::send($action);
        $guard->afterSignal($this->server, $action);

        return $response;
    }
}
