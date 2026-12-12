<?php

namespace Pterodactyl\Dacatz\Models;

use Carbon\CarbonImmutable;
use Pterodactyl\Models\Server;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $server_id
 * @property bool $enabled
 * @property string $status
 * @property string|null $trigger
 * @property string|null $loader
 * @property string|null $minecraft
 * @property array|null $added
 * @property array|null $skipped
 * @property array|null $changes
 * @property string|null $original_startup
 * @property string|null $notice
 * @property bool $notice_dismissed
 * @property CarbonImmutable|null $optimized_at
 * @property CarbonImmutable|null $boot_started_at
 * @property int $boot_checks
 * @property Server $server
 */
class OptimizeServer extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_RUNNING = 'running';
    public const STATUS_AWAITING_BOOT = 'awaiting_boot';
    public const STATUS_DONE = 'done';
    public const STATUS_ROLLED_BACK = 'rolled_back';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SKIPPED = 'skipped';
    public const STATUS_UNDONE = 'undone';

    protected $table = 'dacatz_optimize_servers';

    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected $casts = [
        'server_id' => 'integer',
        'enabled' => 'boolean',
        'added' => 'array',
        'skipped' => 'array',
        'changes' => 'array',
        'notice_dismissed' => 'boolean',
        'optimized_at' => 'immutable_datetime',
        'boot_started_at' => 'immutable_datetime',
        'boot_checks' => 'integer',
    ];

    protected $attributes = ['enabled' => true, 'status' => self::STATUS_PENDING, 'notice_dismissed' => false, 'boot_checks' => 0];

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function busy(): bool
    {
        return $this->status === self::STATUS_RUNNING && $this->updated_at !== null && $this->updated_at->gt(now()->subMinutes(30));
    }
}
