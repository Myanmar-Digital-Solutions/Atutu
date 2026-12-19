<?php

namespace App\Modules\Cloud\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A directory inside one member's locker.
 *
 * Nesting is one level deep in practice but unbounded in schema, because a member
 * who wants year/month/day folders should get them, and the cost of a cycle is
 * caught on write rather than by refusing the shape. A folder is never shared: the
 * locker is one person's, so there is no permission to carry per directory.
 */
class CloudFolder extends Model
{
    protected $table = 'cloud_folders';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'name',
        'parent_id',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function files(): HasMany
    {
        return $this->hasMany(CloudFile::class, 'folder_id');
    }
}
