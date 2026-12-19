<?php

namespace App\Modules\Meetup\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MeetupGroup extends Model
{
    public const VISIBILITY_PUBLIC = 'public';

    public const VISIBILITY_PRIVATE = 'private';

    public const JOIN_OPEN = 'open';

    public const JOIN_APPROVED = 'approved';

    public const JOIN_CLOSED = 'closed';

    public const POST_MEMBERS = 'members';

    public const POST_ORGANISERS = 'organisers';

    /**
     * @var list<string>
     */
    public const VISIBILITIES = [self::VISIBILITY_PUBLIC, self::VISIBILITY_PRIVATE];

    /**
     * @var list<string>
     */
    public const JOIN_POLICIES = [self::JOIN_OPEN, self::JOIN_APPROVED, self::JOIN_CLOSED];

    /**
     * @var list<string>
     */
    public const POST_POLICIES = [self::POST_MEMBERS, self::POST_ORGANISERS];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ARCHIVED = 'archived';

    /**
     * @var list<string>
     */
    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_ARCHIVED];

    public const FALLBACK_TIMEZONE = 'Asia/Yangon';

    /**
     * The Meetup red the launcher tile carries, so a group that never picks a colour still
     * brands its own cards with it.
     */
    public const THEME_COLOR = '#E5484D';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'slug',
        'name',
        'name_myanmar',
        'about',
        'category',
        'tags',
        'owner_user_id',
        'visibility',
        'join_policy',
        'post_policy',
        'city',
        'latitude',
        'longitude',
        'timezone',
        'cover_image',
        'theme_color',
        'is_featured',
        'status',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'latitude' => 'float',
            'longitude' => 'float',
            'is_featured' => 'boolean',
        ];
    }

    /**
     * A group is addressed by id in the app and by slug in a shared link, and both have to
     * resolve to the same row or a link pasted in chat opens the wrong group.
     */
    public function resolveRouteBinding($value, $field = null)
    {
        return is_numeric($value)
            ? $this->newQuery()->whereKey($value)->firstOrFail()
            : $this->newQuery()->where('slug', $value)->firstOrFail();
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(MeetupGroupMember::class, 'group_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(MeetupEvent::class, 'group_id');
    }

    public function posts(): HasMany
    {
        return $this->hasMany(MeetupPost::class, 'group_id');
    }

    public function scopeListable(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE)
            ->where('visibility', self::VISIBILITY_PUBLIC);
    }

    public function scopeInCategory(Builder $query, ?string $category): Builder
    {
        return $category ? $query->where('category', $category) : $query;
    }

    /**
     * A member row that counts towards the roster: an invite the person has not
     * answered is not yet a member, and a banned one never was again.
     */
    public function isJoinable(): bool
    {
        return $this->status === self::STATUS_ACTIVE && $this->join_policy !== self::JOIN_CLOSED;
    }

    public function wallIsOpenTo(User $user): bool
    {
        $membership = $this->members()
            ->where('user_id', $user->id)
            ->where('status', MeetupGroupMember::STATUS_ACTIVE)
            ->first();

        if ($membership === null) {
            return false;
        }

        return $this->post_policy !== self::POST_ORGANISERS || $membership->isOrganiser();
    }
}
