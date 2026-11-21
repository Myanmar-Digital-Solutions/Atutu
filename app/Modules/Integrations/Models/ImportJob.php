<?php

namespace App\Modules\Integrations\Models;

use App\Modules\Shared\Models\Concerns\BelongsToWorkspace;
use App\Modules\Suite\Models\SuiteMember;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ImportJob extends Model
{
    use BelongsToWorkspace;

    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    protected $table = 'import_jobs';

    protected $fillable = [
        'app',
        'subject_type',
        'file_disk',
        'file_path',
        'status',
        'total_rows',
        'processed_rows',
        'failed_rows',
        'error_report',
        'started_by_member_id',
        'started_at',
        'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'error_report' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function startedBy(): BelongsTo
    {
        return $this->belongsTo(SuiteMember::class, 'started_by_member_id');
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->whereIn('status', [self::STATUS_PENDING, self::STATUS_PROCESSING]);
    }
}
