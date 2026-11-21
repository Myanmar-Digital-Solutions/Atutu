<?php

namespace App\Modules\Trade\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TradeOrganizationMember extends Model
{
    public const ROLE_OWNER = 'owner';

    public const ROLE_ADMIN = 'admin';

    public const ROLE_SALES = 'sales';

    public const ROLE_PROCUREMENT = 'procurement';

    public const ROLE_FINANCE = 'finance';

    public const ROLE_APPROVER = 'approver';

    public const ROLE_VIEWER = 'viewer';

    public const CAPABILITY_COMMITTEE = 'committee_member';

    public const CAPABILITY_TREASURY = 'treasury_officer';

    public const CAPABILITY_RECEIVING = 'receiving_officer';

    public const ROLES = [
        self::ROLE_OWNER,
        self::ROLE_ADMIN,
        self::ROLE_SALES,
        self::ROLE_PROCUREMENT,
        self::ROLE_FINANCE,
        self::ROLE_APPROVER,
        self::ROLE_VIEWER,
    ];

    public const STATUS_INVITED = 'invited';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUS_REMOVED = 'removed';

    public const STATUSES = [
        self::STATUS_INVITED,
        self::STATUS_ACTIVE,
        self::STATUS_SUSPENDED,
        self::STATUS_REMOVED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'organization_id',
        'user_id',
        'role',
        'title',
        'capabilities',
        'status',
        'invited_by',
        'invited_at',
        'joined_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'capabilities' => 'array',
            'invited_at' => 'datetime',
            'joined_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(TradeOrganization::class, 'organization_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function hasCapability(string $capability): bool
    {
        return (bool) ($this->capabilities[$capability] ?? false);
    }

    public function canManage(): bool
    {
        return in_array($this->role, [self::ROLE_OWNER, self::ROLE_ADMIN], true);
    }
}
