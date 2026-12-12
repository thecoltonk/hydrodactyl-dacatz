<?php

namespace Pterodactyl\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Total resources a user can spread across servers they create themselves.
 *
 * @property int $id
 * @property int $user_id
 * @property int $memory MiB
 * @property int $cpu percent (100 = 1 core)
 * @property int $disk MiB
 * @property int $servers 0 = no limit (allocated mode only)
 * @property string $limit_mode allocated | concurrent
 * @property int|null $sleep_minutes auto-sleep default for the plan's servers (null/0 = off)
 * @property bool|null $wake_on_join doorbell default for the plan's servers (null = admin default)
 */
class UserPlan extends Model
{
    public const RESOURCE_NAME = 'user_plan';

    /** Everything the user owns counts against the plan. */
    public const MODE_ALLOCATED = 'allocated';

    /** Unlimited servers; RAM/CPU of what's running at once must fit. Disk counts allocated. */
    public const MODE_CONCURRENT = 'concurrent';

    protected $table = 'user_plans';

    protected bool $immutableDates = true;

    protected $casts = ['id' => 'int', 'user_id' => 'int', 'memory' => 'int', 'cpu' => 'int', 'disk' => 'int', 'servers' => 'int', 'sleep_minutes' => 'int', 'wake_on_join' => 'boolean'];

    protected $guarded = ['id', 'created_at', 'updated_at'];

    public static array $validationRules = [
        'user_id' => 'bail|required|integer|exists:users,id',
        'memory' => 'required|integer|min:0',
        'cpu' => 'required|integer|min:0',
        'disk' => 'required|integer|min:0',
        'servers' => 'required|integer|min:0',
        'limit_mode' => 'sometimes|in:allocated,concurrent',
        'sleep_minutes' => 'nullable|integer|min:0|max:10080',
        'wake_on_join' => 'nullable|boolean',
    ];

    public function isConcurrent(): bool
    {
        return $this->limit_mode === self::MODE_CONCURRENT;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
