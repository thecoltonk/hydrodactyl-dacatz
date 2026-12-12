<?php

namespace Pterodactyl\Dacatz\Models;

use Carbon\CarbonImmutable;
use Pterodactyl\Models\Server;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $server_id
 * @property bool|null $enabled null = follow the plan
 * @property int|null $minutes null = plan or admin default
 * @property CarbonImmutable|null $empty_since
 * @property bool $sleeping
 * @property CarbonImmutable|null $slept_at
 * @property CarbonImmutable|null $woke_at
 * @property bool|null $wake_on_join null = plan / admin default
 * @property CarbonImmutable|null $doorbell_listed_at last time the doorbell was told to hold its port
 * @property CarbonImmutable|null $last_join_wake_at
 * @property array|null $join_attempts recent wake attempts: [{at, player}]
 * @property CarbonImmutable|null $doorbell_paused_until
 * @property Server $server
 */
class SleepServer extends Model
{
    protected $table = 'dacatz_sleep_servers';

    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected $casts = [
        'server_id' => 'integer',
        'enabled' => 'boolean',
        'minutes' => 'integer',
        'empty_since' => 'immutable_datetime',
        'sleeping' => 'boolean',
        'slept_at' => 'immutable_datetime',
        'woke_at' => 'immutable_datetime',
        'wake_on_join' => 'boolean',
        'doorbell_listed_at' => 'immutable_datetime',
        'last_join_wake_at' => 'immutable_datetime',
        'join_attempts' => 'array',
        'doorbell_paused_until' => 'immutable_datetime',
    ];

    protected $attributes = ['sleeping' => false];

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }
}
