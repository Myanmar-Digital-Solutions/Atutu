<?php

namespace App\Modules\People\Models;

use App\Modules\Shared\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

class LeaveType extends Model
{
    use BelongsToWorkspace;

    protected $table = 'hr_leave_types';

    protected $fillable = ['name', 'paid', 'annual_allowance', 'is_active'];

    protected function casts(): array
    {
        return ['paid' => 'boolean', 'is_active' => 'boolean', 'annual_allowance' => 'integer'];
    }
}
