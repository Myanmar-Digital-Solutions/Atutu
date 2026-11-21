<?php

namespace App\Modules\Jobs\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class JobTeam extends Model
{
    public const ROLE_OWNER = 'owner';

    public const ROLE_MEMBER = 'member';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_LEFT = 'left';

    public const VISIBILITY_PUBLIC = 'public';

    public const VISIBILITY_UNLISTED = 'unlisted';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'owner_id',
        'uuid',
        'slug',
        'name',
        'profession',
        'headline',
        'description',
        'about',
        'skills',
        'languages',
        'service_area',
        'city',
        'country_code',
        'latitude',
        'longitude',
        'availability',
        'min_rate',
        'max_rate',
        'currency',
        'avatar_url',
        'cover_url',
        'invite_code',
        'visibility',
        'is_active',
        'is_verified',
        'verified_at',
        'verified_by',
        'suspended_at',
        'suspension_reason',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'skills' => 'array',
            'languages' => 'array',
            'availability' => 'array',
            'latitude' => 'float',
            'longitude' => 'float',
            'min_rate' => 'integer',
            'max_rate' => 'integer',
            'is_active' => 'boolean',
            'is_verified' => 'boolean',
            'verified_at' => 'datetime',
            'suspended_at' => 'datetime',
            'rating_avg' => 'float',
            'reviews_count' => 'integer',
            'completed_engagements' => 'integer',
            'total_earnings' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $team): void {
            $team->uuid ??= (string) Str::ulid();
            $team->invite_code ??= self::generateInviteCode();
            $team->slug ??= self::uniqueSlug((string) $team->name);
        });
    }

    public static function generateInviteCode(int $length = 8): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

        do {
            $code = '';

            for ($i = 0; $i < $length; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        } while (self::query()->where('invite_code', $code)->exists());

        return $code;
    }

    public static function uniqueSlug(string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name);

        if ($base === '') {
            $base = 'crew';
        }

        $base = Str::limit($base, 100, '');
        $slug = $base;
        $suffix = 2;

        while (self::query()
            ->where('slug', $slug)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists()) {
            $slug = $base.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(JobTeamMember::class, 'team_id');
    }

    public function activeMembers(): HasMany
    {
        return $this->members()->where('status', self::STATUS_ACTIVE);
    }

    public function shares(): HasMany
    {
        return $this->hasMany(JobShare::class, 'team_id');
    }

    public function engagements(): HasMany
    {
        return $this->hasMany(JobTeamEngagement::class, 'team_id');
    }

    public function earnings(): HasMany
    {
        return $this->hasMany(JobTeamEarning::class, 'team_id');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(JobTeamReview::class, 'team_id');
    }

    public function publishedReviews(): HasMany
    {
        return $this->reviews()->where('status', JobTeamReview::STATUS_PUBLISHED);
    }

    public function scopePublic(Builder $query): Builder
    {
        return $query
            ->where('is_active', true)
            ->whereNull('suspended_at')
            ->where('visibility', self::VISIBILITY_PUBLIC);
    }

    public function isOwnedBy(User $user): bool
    {
        return $this->owner_id === $user->id;
    }

    public function isActive(): bool
    {
        return (bool) $this->is_active;
    }

    public function isVerified(): bool
    {
        return (bool) $this->is_verified;
    }

    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    public function isDiscoverable(): bool
    {
        return $this->isActive()
            && ! $this->isSuspended()
            && $this->visibility === self::VISIBILITY_PUBLIC;
    }

    public function membershipFor(User $user): ?JobTeamMember
    {
        if ($this->relationLoaded('members')) {
            return $this->members->firstWhere('user_id', $user->id);
        }

        return $this->members()->where('user_id', $user->id)->first();
    }

    public function hasActiveMember(User $user): bool
    {
        return $this->activeMembers()->where('user_id', $user->id)->exists();
    }
}
