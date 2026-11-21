<?php

namespace App\Modules\Authorization\Models;

use App\Modules\Shared\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class AccessPolicy extends Model
{
    use BelongsToWorkspace;

    public const EFFECT_ALLOW = 'allow';

    public const EFFECT_DENY = 'deny';

    public const EFFECTS = [self::EFFECT_ALLOW, self::EFFECT_DENY];

    protected $table = 'suite_access_policies';

    protected $fillable = [
        'app',
        'subject_type',
        'name',
        'effect',
        'conditions',
        'priority',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'conditions' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderByDesc('priority')->orderBy('id');
    }
}
