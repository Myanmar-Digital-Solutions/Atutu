<?php

namespace App\Modules\Meetup\Models;

use App\Modules\Meetup\Support\MeetupAccess;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

class MeetupGroupMember extends Model
{
    public const ROLE_OWNER = 'owner';

    public const ROLE_ORGANISER = 'organiser';

    public const ROLE_MEMBER = 'member';

    /**
     * @var list<string>
     */
    public const ROLES = [self::ROLE_OWNER, self::ROLE_ORGANISER, self::ROLE_MEMBER];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_PENDING = 'pending';

    public const STATUS_DECLINED = 'declined';

    public const STATUS_BANNED = 'banned';

    /**
     * @var list<string>
     */
    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_PENDING, self::STATUS_DECLINED, self::STATUS_BANNED];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'group_id',
        'user_id',
        'role',
        'status',
        'invite_source',
        'message',
        'decided_by',
        'decided_at',
        'joined_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'decided_at' => 'datetime',
            'joined_at' => 'datetime',
        ];
    }

    /**
     * `MeetupAccess` memoises memberships so a wall of twenty group cards is not twenty
     * queries. That memo is only honest while nobody changes the roster, and one request
     * both writes a membership and renders the flags that come from it — so any row change
     * drops it. Without this, a member who just left is still told `is_member: true`.
     */
    protected static function booted(): void
    {
        static::saved(function (): void {
            MeetupAccess::forget();
        });

        static::deleted(function (): void {
            MeetupAccess::forget();
        });
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(MeetupGroup::class, 'group_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Both halves of the queue answer to one screen, so the row records who acted.
     */
    public function markDecided(User $decider, string $status): self
    {
        $this->status = $status;
        $this->decided_by = $decider->id;
        $this->decided_at = Carbon::now();

        if ($status === self::STATUS_ACTIVE) {
            $this->joined_at = $this->joined_at ?? Carbon::now();
        }

        $this->save();

        return $this;
    }

    /**
     * A pending request is not a member; a banned one is not even a candidate.
     */
    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function isOrganiser(): bool
    {
        return $this->isActive() && in_array($this->role, [self::ROLE_OWNER, self::ROLE_ORGANISER], true);
    }
}
