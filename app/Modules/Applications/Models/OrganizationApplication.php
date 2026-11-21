<?php

namespace App\Modules\Applications\Models;

use App\Modules\Shared\Models\Concerns\BelongsToWorkspace;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The launcher's authority on whether one workspace may open one app.
 *
 * Rows are created enabled when a workspace is set up or a subscription grants an
 * app; a missing row means the app predates enablement and stays available by
 * default until licensing is switched on (see ApplicationRegistry).
 */
class OrganizationApplication extends Model
{
    use BelongsToWorkspace;

    public const STATUS_ENABLED = 'enabled';

    public const STATUS_DISABLED = 'disabled';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUSES = [self::STATUS_ENABLED, self::STATUS_DISABLED, self::STATUS_SUSPENDED];

    protected $table = 'organization_applications';

    protected $fillable = [
        'app',
        'status',
        'enabled_at',
        'disabled_at',
        'changed_by_member_id',
    ];

    protected function casts(): array
    {
        return [
            'enabled_at' => 'datetime',
            'disabled_at' => 'datetime',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(SuiteMember::class, 'changed_by_member_id');
    }

    public function scopeEnabled(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ENABLED);
    }

    public function isAvailable(): bool
    {
        return $this->status === self::STATUS_ENABLED;
    }
}
