<?php

namespace App\Modules\Authorization\Models;

use App\Modules\Shared\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

class ModulePermission extends Model
{
    use BelongsToWorkspace;

    protected $table = 'suite_module_permissions';

    protected $fillable = [
        'app',
        'subject_type',
        'action',
        'min_role',
    ];
}
