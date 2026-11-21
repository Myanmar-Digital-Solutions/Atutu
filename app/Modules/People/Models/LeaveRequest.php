<?php

namespace App\Modules\People\Models;

use App\Modules\Organization\Models\EmployeeProfile;
use App\Modules\Shared\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LeaveRequest extends Model
{
    use BelongsToWorkspace;

    protected $table = 'hr_leave_requests';

    protected $fillable = ['employee_profile_id', 'leave_type_id', 'from_date', 'to_date', 'reason', 'status', 'reviewed_by_member_id', 'reviewed_at'];

    protected function casts(): array
    {
        return ['from_date' => 'date', 'to_date' => 'date', 'reason' => 'encrypted', 'reviewed_at' => 'datetime'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(EmployeeProfile::class, 'employee_profile_id');
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class, 'leave_type_id');
    }
}
