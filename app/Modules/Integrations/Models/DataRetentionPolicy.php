<?php

namespace App\Modules\Integrations\Models;

use App\Modules\Shared\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class DataRetentionPolicy extends Model
{
    use BelongsToWorkspace;

    public const ACTION_PURGE = 'purge';

    public const ACTION_ANONYMIZE = 'anonymize';

    public const ACTIONS = [self::ACTION_PURGE, self::ACTION_ANONYMIZE];

    protected $table = 'data_retention_policies';

    protected $fillable = [
        'subject_type',
        'retain_days',
        'action',
        'is_active',
        'last_run_at',
    ];

    protected function casts(): array
    {
        return [
            'retain_days' => 'integer',
            'is_active' => 'boolean',
            'last_run_at' => 'datetime',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
