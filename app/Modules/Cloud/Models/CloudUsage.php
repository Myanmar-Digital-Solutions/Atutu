<?php

namespace App\Modules\Cloud\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The last reading of what a member holds, kept so the app can draw a storage gauge
 * without running one aggregate per metered source.
 *
 * This is a cache with a schema, not a ledger. Every column is reproducible from the
 * rows that own the bytes, `cloud:reconcile` rewrites the whole row, and a source the
 * deployment does not meter is reported as excluded (`is_complete` false) rather than
 * quietly recorded as zero — a member deciding whether to buy more space is owed the
 * difference between "nothing" and "not counted".
 */
class CloudUsage extends Model
{
    protected $table = 'cloud_usage';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'locker_bytes',
        'docscan_bytes',
        'grabit_bytes',
        'chat_bytes',
        'moment_bytes',
        'voice_bytes',
        'metered_bytes',
        'quota_bytes',
        'over_since',
        'enforced_at',
        'is_complete',
        'counted_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'locker_bytes' => 'integer',
            'docscan_bytes' => 'integer',
            'grabit_bytes' => 'integer',
            'chat_bytes' => 'integer',
            'moment_bytes' => 'integer',
            'voice_bytes' => 'integer',
            'metered_bytes' => 'integer',
            'quota_bytes' => 'integer',
            'over_since' => 'datetime',
            'enforced_at' => 'datetime',
            'is_complete' => 'boolean',
            'counted_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The reading as the client sees it: a byte figure per source, with a source this
     * deployment does not meter flagged as excluded rather than shown as empty.
     *
     * @return list<array<string, mixed>>
     */
    public function breakdown(): array
    {
        $rows = [
            ['key' => 'locker', 'column' => 'locker_bytes', 'metered' => true],
            ['key' => 'docscan', 'column' => 'docscan_bytes', 'metered' => 'docscan'],
            ['key' => 'grabit', 'column' => 'grabit_bytes', 'metered' => 'grabit'],
            ['key' => 'chat', 'column' => 'chat_bytes', 'metered' => 'chat'],
            ['key' => 'moments', 'column' => 'moment_bytes', 'metered' => 'moments'],
            ['key' => 'voice', 'column' => 'voice_bytes', 'metered' => 'voice'],
        ];

        $out = [];

        foreach ($rows as $row) {
            $counted = $row['metered'] === true
                || (bool) config('atutu.cloud.meter.'.$row['metered'], false);

            $out[] = [
                'source' => $row['key'],
                'bytes' => $counted ? (int) $this->{$row['column']} : 0,
                'counted' => $counted,
            ];
        }

        return $out;
    }
}
