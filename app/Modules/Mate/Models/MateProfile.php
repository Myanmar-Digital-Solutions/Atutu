<?php

namespace App\Modules\Mate\Models;

use App\Modules\Chat\Models\Conversation;
use App\Modules\Mate\Support\MateMedia;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * The half of a member that Mate shows to strangers.
 *
 * A profile is created lazily, the first time a member opens the tile, because Mate is
 * opt-in and an account that never chose it should not sit in the deck.
 */
class MateProfile extends Model
{
    public const GENDERS = ['female', 'male', 'other'];

    public const SEEKING = ['female', 'male', 'everyone'];

    protected $table = 'mate_profiles';

    protected $fillable = [
        'user_id',
        'handle',
        'bio',
        'gender',
        'seeking',
        'city',
        'timezone',
        'interests',
        'avatar_seed',
        'avatar_equipped',
        'voice_intro_path',
        'voice_intro_seconds',
        'is_discoverable',
        'last_seen_at',
        'vip_expires_at',
        'profile_completed_at',
    ];

    protected function casts(): array
    {
        return [
            'interests' => 'array',
            'avatar_equipped' => 'array',
            'avatar_seed' => 'integer',
            'voice_intro_seconds' => 'integer',
            'likes_received' => 'integer',
            'matches_count' => 'integer',
            'posts_count' => 'integer',
            'gifts_received' => 'integer',
            'is_discoverable' => 'boolean',
            'last_seen_at' => 'datetime',
            'vip_expires_at' => 'datetime',
            'profile_completed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function matches(): HasMany
    {
        return $this->hasMany(MateMatch::class, 'lower_user_id', 'user_id');
    }

    public function posts(): HasMany
    {
        return $this->hasMany(MatePost::class, 'user_id', 'user_id');
    }

    public function isVip(): bool
    {
        return $this->vip_expires_at !== null && $this->vip_expires_at->isFuture();
    }

    /**
     * Days left, or null for a member who is not running a subscription.
     */
    public function vipDaysLeft(): ?int
    {
        if (! $this->isVip()) {
            return null;
        }

        return (int) max(1, Carbon::now()->diffInDays($this->vip_expires_at, false) + 1);
    }

    /**
     * The identity a stranger is allowed to see, and nothing else.
     *
     * Until two members match, Mate is a room of anonymous people, so this projection — not
     * the User row — is what the deck, the voice queue and the room list hand out. It carries
     * no email, no phone, no username and no real name, and it is deliberately a value array
     * so a caller cannot accidentally `->load()` its way back to the account behind it.
     *
     * @return array<string, mixed>
     */
    public function toStrangerCard(bool $revealed = false): array
    {
        $this->loadMissing('user:id,name,avatar_url');
        $user = $this->user;

        return [
            'user_id' => $revealed ? (int) $this->user_id : null,
            'handle' => $this->handle,
            'display_name' => $revealed ? (string) ($user?->name ?? $this->handle) : $this->handle,
            'avatar_url' => $revealed ? $user?->avatar_url : null,
            'bio' => $this->bio,
            'city' => $this->city,
            'gender' => $this->gender,
            'interests' => array_slice((array) ($this->interests ?? []), 0, 6),
            'avatar' => [
                'seed' => (int) $this->avatar_seed,
                'equipped' => (array) ($this->avatar_equipped ?? []),
            ],
            'voice_intro' => $this->voice_intro_path === null ? null : [
                'seconds' => (int) $this->voice_intro_seconds,
                'url' => MateMedia::url($this->voice_intro_path),
            ],
            'is_vip' => $this->isVip(),
            'is_revealed' => $revealed,
            'last_seen' => $this->last_seen_at?->toIso8601String(),
        ];
    }

    /**
     * The full card, for the owner's own screen and for a matched peer.
     *
     * @return array<string, mixed>
     */
    public function toDetail(): array
    {
        return $this->toStrangerCard(true) + [
            'seeking' => $this->seeking,
            'timezone' => $this->timezone,
            'is_discoverable' => (bool) $this->is_discoverable,
            'stats' => [
                'likes_received' => (int) $this->likes_received,
                'matches' => (int) $this->matches_count,
                'posts' => (int) $this->posts_count,
                'gifts' => (int) $this->gifts_received,
            ],
            'vip_days_left' => $this->vipDaysLeft(),
            'diamonds' => MateWallet::forUser((int) $this->user_id)->diamonds,
        ];
    }

    public static function forUser(int $userId): self
    {
        return self::query()->firstOrCreate(
            ['user_id' => $userId],
            [
                'handle' => self::reserveHandle($userId),
                'avatar_seed' => random_int(1, 4294967295),
            ],
        );
    }

    /**
     * A handle nobody has taken yet.
     *
     * The word list is small and the suffix is the user id in base 36, which keeps a first
     * handle readable ("sunny-4b") while making a collision impossible without a retry loop.
     */
    public static function reserveHandle(int $userId): string
    {
        $words = [
            'sunny', 'quiet', 'amber', 'velvet', 'paper', 'lantern', 'harbor', 'meadow',
            'cinder', 'willow', 'marble', 'indigo', 'sparrow', 'clover', 'pebble', 'ember',
        ];

        $base = $words[$userId % count($words)];
        $handle = $base.'-'.base_convert((string) $userId, 10, 36);

        while (self::query()->where('handle', $handle)->exists()) {
            $handle = $base.'-'.base_convert((string) random_int(1000, 999999), 10, 36);
        }

        return $handle;
    }

    /**
     * Keep the visible handle inside the column and out of someone's real name.
     */
    public static function normaliseHandle(?string $raw, int $userId): string
    {
        $slug = preg_replace('/[^a-z0-9_-]+/i', '', (string) $raw) ?? '';
        $slug = mb_strtolower(mb_substr($slug, 0, 18));

        if ($slug === '') {
            return self::reserveHandle($userId);
        }

        $candidate = $slug;
        $try = 0;

        while (self::query()->where('handle', $candidate)->where('user_id', '!=', $userId)->exists()) {
            $candidate = $slug.'-'.(++$try);
        }

        return $candidate;
    }

    /**
     * The conversation this pair shares, if one was ever opened.
     */
    public function conversationWith(int $otherUserId): ?Conversation
    {
        $match = MateMatch::between($this->user_id, $otherUserId);

        return $match?->conversation_id === null ? null : Conversation::find($match->conversation_id);
    }
}
