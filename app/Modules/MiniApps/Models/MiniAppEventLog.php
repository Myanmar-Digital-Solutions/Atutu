<?php

namespace App\Modules\MiniApps\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One delivery of a cross-app platform event.
 *
 * When a member asks why their points arrived late, or why a job applicant got a
 * chat thread, this is the record that answers it.
 */
class MiniAppEventLog extends Model
{
    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SKIPPED = 'skipped';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'reference',
        'event',
        'publisher_slug',
        'listener_slug',
        'listener',
        'actor_id',
        'payload',
        'status',
        'error',
        'duration_ms',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'duration_ms' => 'integer',
        ];
    }
}
