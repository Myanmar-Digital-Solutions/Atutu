<?php

namespace App\Modules\MiniApps\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The bundle one member's phone last reported having, one row per mini app.
 *
 * This is telemetry, not authority: a member with several devices keeps the newest
 * report, which is enough to answer "is an update waiting" without inventing a device
 * registry the launcher does not need.
 */
class MiniAppInstall extends Model
{
    public const STATUS_INSTALLED = 'installed';

    public const STATUS_UPDATED = 'updated';

    public const STATUS_FAILED = 'failed';

    public const STATUS_REMOVED = 'removed';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'slug',
        'version',
        'channel',
        'tier',
        'platform',
        'host_version',
        'device',
        'status',
        'artifact_bytes',
        'duration_ms',
        'error',
        'last_seen_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'artifact_bytes' => 'integer',
            'duration_ms' => 'integer',
            'last_seen_at' => 'datetime',
        ];
    }
}
