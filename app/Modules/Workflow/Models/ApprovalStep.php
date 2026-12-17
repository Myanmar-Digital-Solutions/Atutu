<?php

namespace App\Modules\Workflow\Models;

use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApprovalStep extends Model
{
    public const STATUS_WAITING = 'waiting';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_SKIPPED = 'skipped';

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'approval_steps';

    protected $fillable = [
        'approval_id',
        'position',
        'approver_member_id',
        'min_role',
        'status',
        'decided_by_member_id',
        'decided_at',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'decided_at' => 'datetime',
        ];
    }

    public function approval(): BelongsTo
    {
        return $this->belongsTo(Approval::class, 'approval_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(SuiteMember::class, 'approver_member_id');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(SuiteMember::class, 'decided_by_member_id');
    }

    public function appliesTo(SuiteMember $member): bool
    {
        if ($this->approver_member_id !== null) {
            return (int) $this->approver_member_id === (int) $member->id;
        }

        if ($this->min_role !== null) {
            return $member->canInApp($this->approval->app, $this->min_role);
        }

        // A step with no approver and no role floor is open to any admin.
        return $member->atLeast(SuiteMember::ROLE_ADMIN);
    }
}
