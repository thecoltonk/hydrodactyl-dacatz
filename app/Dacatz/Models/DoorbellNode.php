<?php

namespace Pterodactyl\Dacatz\Models;

use Carbon\CarbonImmutable;
use Pterodactyl\Models\Node;
use Illuminate\Support\Str;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A node's doorbell daemon: its token (hashed), the key the panel signs
 * /release calls with, and what it reported on its last poll.
 *
 * @property int $id
 * @property int $node_id
 * @property string $token_hash
 * @property string $release_key decrypted on read
 * @property int|null $api_port
 * @property string|null $api_scheme
 * @property string|null $version
 * @property int $ports_held
 * @property string|null $last_ip
 * @property CarbonImmutable|null $last_seen_at
 * @property Node $node
 */
class DoorbellNode extends Model
{
    public const TOKEN_PREFIX = 'dzdb_';

    /** Seen within this long = online. The daemon polls every 12 s by default. */
    public const ONLINE_SECONDS = 90;

    protected $table = 'dacatz_doorbell_nodes';

    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected $hidden = ['token_hash', 'release_key'];

    protected $casts = [
        'node_id' => 'integer',
        'release_key' => 'encrypted',
        'api_port' => 'integer',
        'ports_held' => 'integer',
        'last_seen_at' => 'immutable_datetime',
    ];

    protected $attributes = ['ports_held' => 0];

    public function node(): BelongsTo
    {
        return $this->belongsTo(Node::class);
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function findByToken(string $token): ?self
    {
        if (!str_starts_with($token, self::TOKEN_PREFIX) || strlen($token) > 128) {
            return null;
        }

        return self::query()->with('node')->where('token_hash', self::hashToken($token))->first();
    }

    /**
     * New token and release key for a node (replacing any old ones). Returns
     * the plain token: it is only ever shown once.
     */
    public static function reset(Node $node): string
    {
        $token = self::TOKEN_PREFIX . Str::random(48);
        self::query()->updateOrCreate(['node_id' => $node->id], [
            'token_hash' => self::hashToken($token),
            'release_key' => Str::random(48),
        ]);

        return $token;
    }

    public function online(): bool
    {
        return $this->last_seen_at !== null && $this->last_seen_at->gt(now()->subSeconds(self::ONLINE_SECONDS));
    }
}
