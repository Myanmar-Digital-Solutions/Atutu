<?php

namespace App\Modules\Mate\Models;

use App\Modules\Mate\Support\MateMedia;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A post in the Mate feed — text, up to four pictures, or a voice note.
 *
 * This is not a second Moments. Moments is the platform's social graph, built on people you
 * already know; Mate's feed is deliberately separate because its audience is strangers who
 * matched you five minutes ago, and the privacy answer for "who can see my voice" is different
 * in each place. A member who wants one audience can share a Mate post into Moments.
 */
class MatePost extends Model
{
    public const VISIBILITIES = ['public', 'matches', 'self'];

    public const STATUSES = ['live', 'hidden', 'removed'];

    protected $table = 'mate_posts';

    protected $fillable = [
        'user_id',
        'body',
        'media',
        'voice_path',
        'voice_seconds',
        'tags',
        'visibility',
        'is_pinned',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'media' => 'array',
            'tags' => 'array',
            'voice_seconds' => 'integer',
            'likes_count' => 'integer',
            'comments_count' => 'integer',
            'gifts_count' => 'integer',
            'views_count' => 'integer',
            'is_pinned' => 'boolean',
        ];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(MateProfile::class, 'user_id', 'user_id');
    }

    public function likes(): HasMany
    {
        return $this->hasMany(MatePostLike::class, 'post_id');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(MatePostComment::class, 'post_id');
    }

    public function gifts(): HasMany
    {
        return $this->hasMany(MateGiftSend::class, 'post_id');
    }

    public function scopeVisible(Builder $query): Builder
    {
        return $query->where('status', 'live')->where('visibility', '!=', self::VISIBILITIES[2]);
    }

    public function isVoiceOnly(): bool
    {
        return $this->voice_path !== null && ($this->body === null || trim((string) $this->body) === '');
    }

    /**
     * Whether one member may open this post at all.
     *
     * The timeline encodes the same rule in SQL; this is the single-row version, so a link handed
     * to somebody who never matched cannot read a post the author meant for matches only.
     */
    public function isVisibleTo(int $viewerId): bool
    {
        if ($this->status !== 'live') {
            return false;
        }

        if ($this->visibility === 'public' || (int) $this->user_id === $viewerId) {
            return true;
        }

        return $this->visibility === 'matches' && MateMatch::between((int) $this->user_id, $viewerId) !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toClient(?int $viewerId = null, bool $liked = false): array
    {
        $this->loadMissing('profile:id,user_id,handle,avatar_seed,vip_expires_at');
        $profile = $this->profile;
        $revealed = $viewerId !== null
            && ((int) $this->user_id === $viewerId || MateMatch::between($this->user_id, $viewerId) !== null);

        return [
            'id' => (int) $this->id,
            'body' => $this->body,
            'media' => array_map(
                static fn (array $item): array => [
                    'kind' => $item['kind'] ?? 'image',
                    'url' => isset($item['path']) ? MateMedia::url((string) $item['path']) : null,
                    'width' => $item['width'] ?? null,
                    'height' => $item['height'] ?? null,
                ],
                array_slice((array) ($this->media ?? []), 0, 4),
            ),
            'voice' => $this->voice_path === null ? null : [
                'url' => MateMedia::url($this->voice_path),
                'seconds' => (int) $this->voice_seconds,
            ],
            'tags' => array_slice((array) ($this->tags ?? []), 0, 5),
            'visibility' => $this->visibility,
            'author' => [
                'user_id' => $revealed ? (int) $this->user_id : null,
                'handle' => $profile?->handle,
                'avatar_seed' => (int) ($profile?->avatar_seed ?? 0),
                'is_vip' => $profile?->isVip() ?? false,
                'is_matched' => $revealed,
                'is_mine' => $viewerId !== null && (int) $this->user_id === $viewerId,
            ],
            'stats' => [
                'likes' => (int) $this->likes_count,
                'comments' => (int) $this->comments_count,
                'gifts' => (int) $this->gifts_count,
                'views' => (int) $this->views_count,
            ],
            'is_liked' => $liked,
            'is_mine' => $viewerId !== null && (int) $this->user_id === $viewerId,
            'is_pinned' => (bool) $this->is_pinned,
            'at' => $this->created_at?->toIso8601String(),
        ];
    }
}
