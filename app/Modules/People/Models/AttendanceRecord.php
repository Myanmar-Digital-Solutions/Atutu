<?php

namespace App\Modules\People\Models;

use App\Modules\Organization\Models\EmployeeProfile;
use App\Modules\Shared\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceRecord extends Model
{
    use BelongsToWorkspace;

    protected $table = 'hr_attendance_records';

    public const SOURCE_WEB = 'web';

    public const SOURCE_MANUAL = 'manual';

    protected $fillable = ['employee_profile_id', 'checked_in_at', 'checked_out_at', 'source', 'note'];

    protected function casts(): array
    {
        return ['checked_in_at' => 'datetime', 'checked_out_at' => 'datetime'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(EmployeeProfile::class, 'employee_profile_id');
    }
}
