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
    ];

    protected $attributes = ['sleeping' => false];

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }
}
