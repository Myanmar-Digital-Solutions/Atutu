<?php

namespace App\Modules\Organization\Models;

use App\Modules\Shared\Models\Concerns\BelongsToWorkspace;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The HRMS anchor row for one employed person inside one workspace.
 *
 * A seat (`suite_members`) says what a person may open; an employee profile says
 * who pays them. Payroll in a later phase reads this row, never the seat.
 */
class EmployeeProfile extends Model
{
    use BelongsToWorkspace;

    public const TYPE_FULL_TIME = 'full_time';

    public const TYPE_PART_TIME = 'part_time';

    public const TYPE_CONTRACT = 'contract';

    public const TYPE_INTERN = 'intern';

    public const TYPES = [self::TYPE_FULL_TIME, self::TYPE_PART_TIME, self::TYPE_CONTRACT, self::TYPE_INTERN];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ON_LEAVE = 'on_leave';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUS_OFFBOARDED = 'offboarded';

    public const GENDER_MALE = 'male';

    public const GENDER_FEMALE = 'female';

    public const GENDER_OTHER = 'other';

    public const GENDERS = [self::GENDER_MALE, self::GENDER_FEMALE, self::GENDER_OTHER];

    protected $table = 'employee_profiles';

    protected $fillable = [
        'user_id',
        'employee_code',
        'job_title',
        'job_grade',
        'local_name',
        'known_as',
        'phone',
        'date_of_birth',
        'gender',
        'home_address',
        'nationality',
        'department_id',
        'branch_id',
        'reports_to_member_id',
        'employment_type',
        'hired_at',
        'probation_end_on',
        'contract_start_on',
        'contract_end_on',
        'resigned_on',
        'status',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'hired_at' => 'date',
            'date_of_birth' => 'date',
            'probation_end_on' => 'date',
            'contract_start_on' => 'date',
            'contract_end_on' => 'date',
            'resigned_on' => 'date',
            'metadata' => 'array',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(SuiteMember::class, 'reports_to_member_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }
}
