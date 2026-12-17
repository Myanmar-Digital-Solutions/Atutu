<?php

declare(strict_types=1);

namespace App\Modules\Territory\Models;

use App\Modules\Shared\Models\Concerns\KeepsPlatformConnection;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A user's hold on a piece of the country.
 *
 * This is not a suite seat: `suite_members.role` says what a person may do inside one
 * company's workspace, while an agent hold says what ground they represent Atutu on.
 * The two are independent — a township agent may run their own workspace as its
 * owner, and neither role implies the other.
 *
 * `exclusive_key` is written by the model and never by a caller. It is the database's
 * copy of "this township has a holder", and leaving it to each caller to set is how
 * a second active exclusive slips in under load.
 */
class TerritoryAgent extends Model
{
    use KeepsPlatformConnection;

    public const KIND_EXCLUSIVE = 'exclusive';

    public const KIND_ASSOCIATE = 'associate';

    /**
     * @var list<string>
     */
    public const KINDS = [self::KIND_EXCLUSIVE, self::KIND_ASSOCIATE];

    public const STATUS_PENDING = 'pending';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUS_EXPIRED = 'expired';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_ACTIVE,
        self::STATUS_REJECTED,
        self::STATUS_SUSPENDED,
        self::STATUS_EXPIRED,
    ];

    /**
     * @var array<string, string>
     */
    public const STATUS_LABELS = [
        self::STATUS_PENDING => 'Under review',
        self::STATUS_ACTIVE => 'Active',
        self::STATUS_REJECTED => 'Rejected',
        self::STATUS_SUSPENDED => 'Suspended',
        self::STATUS_EXPIRED => 'Expired',
    ];

    protected $table = 'territory_agents';

    protected $fillable = [
        'user_id',
        'territory_id',
        'kind',
        'status',
        'application_note',
        'review_note',
        'requested_at',
        'decided_by',
        'decided_at',
        'appointed_at',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'requested_at' => 'datetime',
            'decided_at' => 'datetime',
            'appointed_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $agent): void {
            $agent->forceFill(['exclusive_key' => $agent->holdsExclusiveGround() ? 'territory-'.$agent->territory_id : null]);
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function territory(): BelongsTo
    {
        return $this->belongsTo(GeoDivision::class, 'territory_id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function businessLinks(): HasMany
    {
        return $this->hasMany(TerritoryBusinessLink::class, 'agent_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function scopeForUser(Builder $query, int $userId): Builder
    {
        return $query->where('user_id', $userId);
    }

    /**
     * The seat a signed-in person is trusted with: an exclusive hold outranks an
     * associate one, and a bigger territory outranks a smaller one, so someone who
     * holds a state and two townships lands on the state console by default.
     */
    /**
     * @return Collection<int, static>
     */
    public static function liveSeatsFor(int $userId): Collection
    {
        return static::query()
            ->with('territory')
            ->forUser($userId)
            ->live()
            ->get();
    }

    /**
     * Exclusivity outranks size of ground, because an အပိုင်စား hold is the promise
     * the platform made to that territory and is the one seat the person is
     * expected to be operating as.
     */
    private function seatWeight(): int
    {
        $level = match ($this->territory?->level) {
            GeoDivision::LEVEL_REGION => 3,
            GeoDivision::LEVEL_DISTRICT => 2,
            default => 1,
        };

        return ($this->isExclusive() ? 10 : 0) + $level;
    }

    /**
     * The seat a request is acted through: the one this person switched to, if it is
     * still theirs and still live, otherwise their heaviest hold. A stale session
     * value falls back instead of granting nothing, so a suspended appointment does
     * not strand the person who also holds a live one.
     */
    public static function resolveSeat(int $userId, ?int $preferredId): ?self
    {
        $seats = static::liveSeatsFor($userId);

        if ($seats->isEmpty()) {
            return null;
        }

        return ($preferredId === null ? null : $seats->first(fn (self $agent): bool => $agent->id === $preferredId))
            ?? $seats->sortByDesc(fn (self $agent): int => $agent->seatWeight())->first();
    }

    /**
     * Active and not past its end date. The date is read here rather than swept by a
     * scheduler, because an appointment that has run out must stop working the
     * instant it is looked at, even if nothing has ticked since.
     */
    public function scopeLive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE)
            ->where(function (Builder $query): void {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            });
    }

    public function isExclusive(): bool
    {
        return $this->kind === self::KIND_EXCLUSIVE;
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function hasExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function isLive(): bool
    {
        return $this->isActive() && ! $this->hasExpired();
    }

    public function holdsExclusiveGround(): bool
    {
        return $this->isLive() && $this->isExclusive() && $this->territory_id !== null;
    }

    /**
     * @return list<int>
     */
    public function visibleTerritoryIds(): array
    {
        return $this->territory_id === null ? [] : GeoDivision::subtreeIds([(int) $this->territory_id]);
    }

    public function label(): string
    {
        return ($this->isExclusive() ? 'Exclusive' : 'Associate').' · '.($this->territory?->fullName() ?? 'unassigned');
    }
}
