<?php

namespace Pterodactyl\Dacatz\Models;

use Pterodactyl\Models\Server;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $server_id
 * @property bool $enabled
 * @property string|null $channel_id
 * @property string|null $server_name
 * @property string $status
 * @property string|null $jar
 * @property string|null $loader
 * @property string|null $minecraft
 * @property string|null $version_id
 * @property string|null $error
 * @property Server $server
 */
class CordServer extends Model
{
    public const STATUS_INSTALLING = 'installing';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_REMOVING = 'removing';
    public const STATUS_OFF = 'off';
    public const STATUS_FAILED = 'failed';

    protected $table = 'dacatz_cord_servers';

    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected $casts = ['enabled' => 'boolean', 'server_id' => 'integer'];

    protected $attributes = ['enabled' => false, 'status' => self::STATUS_OFF];

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public static function for(Server $server): self
    {
        return self::query()->firstOrNew(['server_id' => $server->id]);
    }

    public function busy(): bool
    {
        return in_array($this->status, [self::STATUS_INSTALLING, self::STATUS_REMOVING], true)
            && $this->updated_at !== null && $this->updated_at->gt(now()->subMinutes(15));
    }
}
