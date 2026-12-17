<?php

namespace App\Modules\Workflow\Models;

use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Support\BusinessSchema;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApprovalAction extends Model
{
    public const UPDATED_AT = null;

    public const ACTION_SUBMITTED = 'submitted';

    public const ACTION_APPROVED = 'approved';

    public const ACTION_REJECTED = 'rejected';

    public const ACTION_RETURNED = 'returned';

    public const ACTION_COMMENTED = 'commented';

    public const ACTION_CANCELLED = 'cancelled';

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'approval_actions';

    protected $fillable = [
        'approval_id',
        'step_id',
        'user_id',
        'action',
        'note',
        'acted_at',
    ];

    protected function casts(): array
    {
        return [
            'acted_at' => 'datetime',
        ];
    }

    public function approval(): BelongsTo
    {
        return $this->belongsTo(Approval::class, 'approval_id');
    }

    public function step(): BelongsTo
    {
        return $this->belongsTo(ApprovalStep::class, 'step_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(SuiteMember::class, 'user_id', 'user_id');
    }
}
