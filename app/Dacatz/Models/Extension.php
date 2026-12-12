<?php

namespace Pterodactyl\Dacatz\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Pterodactyl\Models\UserPlan;

/**
 * One Da Catz feature flag.
 *
 * @property string $key
 * @property bool $enabled
 * @property string $scope everyone | plans
 */
class Extension extends Model
{
    public const SCOPE_EVERYONE = 'everyone';
    public const SCOPE_PLANS = 'plans';

    protected $table = 'dacatz_extensions';

    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['key', 'enabled', 'scope'];

    protected $casts = ['enabled' => 'bool'];

    public function plans(): BelongsToMany
    {
        return $this->belongsToMany(UserPlan::class, 'dacatz_extension_plan', 'extension', 'user_plan_id');
    }
}
