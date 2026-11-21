<?php

namespace App\Modules\Authorization\Models;

use App\Modules\Shared\Models\Concerns\BelongsToWorkspace;
use App\Modules\Suite\Models\SuiteMember;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RolePermission extends Model
{
    use BelongsToWorkspace;

    protected $table = 'suite_role_permissions';

    protected $fillable = [
        'app',
        'role',
        'permission_id',
        'granted_by_member_id',
    ];

    public function permission(): BelongsTo
    {
        return $this->belongsTo(Permission::class, 'permission_id');
    }

    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(SuiteMember::class, 'granted_by_member_id');
    }
}
