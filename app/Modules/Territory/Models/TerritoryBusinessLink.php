<?php

declare(strict_types=1);

namespace App\Modules\Territory\Models;

use App\Modules\MiniApps\Models\Business;
use App\Modules\Shared\Models\Concerns\BelongsToTerritory;
use App\Modules\Shared\Models\Concerns\KeepsPlatformConnection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What an agent knows about one merchant: who brought it onto the platform, who
 * looks after it now, and the contact the agent actually calls.
 *
 * The row belongs to the agent, not to the listing. `businesses` stays the seller's
 * own record and an agent never edits it from here, because a township representative
 * changing a shop's name or phone would be the most damaging write the platform could
 * hand out. What an agent may keep is their side of the relationship, and this table
 * is exactly that.
 *
 * `territory_id` is copied from the merchant's own township rather than chosen, so
 * the roster of an area cannot be padded by filing a merchant into the wrong
 * territory. `TerritoryBusinessLinkService` resolves it; the scope in
 * `BelongsToTerritory` then refuses anything outside the seat's ground.
 */
class TerritoryBusinessLink extends Model
{
    use BelongsToTerritory;
    use KeepsPlatformConnection;

    public const ROLE_MANAGED = 'managed';

    public const ROLE_REFERRED = 'referred';

    public const ROLE_VERIFIED = 'verified';

    /**
     * @var list<string>
     */
    public const ROLES = [self::ROLE_MANAGED, self::ROLE_REFERRED, self::ROLE_VERIFIED];

    /**
     * @var array<string, string>
     */
    public const ROLE_LABELS = [
        self::ROLE_MANAGED => 'Managed by me',
        self::ROLE_REFERRED => 'I brought them in',
        self::ROLE_VERIFIED => 'I verified them',
    ];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ARCHIVED = 'archived';

    /**
     * @var list<string>
     */
    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_ARCHIVED];

    protected $table = 'territory_business_links';

    protected $fillable = [
        'agent_id',
        'business_id',
        'role',
        'status',
        'contact_name',
        'contact_phone',
        'note',
        'since_at',
    ];

    protected function casts(): array
    {
        return [
            'since_at' => 'datetime',
        ];
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(TerritoryAgent::class, 'agent_id');
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class)->withTrashed();
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    /**
     * The acting seat's own book, which the scope has already narrowed to its
     * ground — this is the difference between "my merchants" and "the township's".
     */
    public function scopeMine(Builder $query, int $agentId): Builder
    {
        return $query->where('agent_id', $agentId);
    }

    public function scopeRole(Builder $query, string $role): Builder
    {
        return $query->where('role', $role);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }
}
