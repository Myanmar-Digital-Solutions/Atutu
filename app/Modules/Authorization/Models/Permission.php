<?php

namespace App\Modules\Authorization\Models;

use App\Modules\Shared\Models\Concerns\KeepsPlatformConnection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Permission extends Model
{
    use KeepsPlatformConnection;

    protected $table = 'suite_permissions';

    protected $fillable = [
        'app',
        'key',
        'label',
        'description',
        'is_system',
    ];

    protected function casts(): array
    {
        return [
            'is_system' => 'boolean',
        ];
    }

    public function roleGrants(): HasMany
    {
        return $this->hasMany(RolePermission::class, 'permission_id');
    }

    public function userOverrides(): HasMany
    {
        return $this->hasMany(UserPermission::class, 'permission_id');
    }

    /**
     * The `app.key` form every caller uses, so a permission is one string in code.
     */
    public function qualifiedKey(): string
    {
        return $this->app.'.'.$this->key;
    }
}
