<?php

namespace App\Modules\Shorts\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One vertical clip a member published — the TikTok habit, but inside Atutu, where
 * the caption can point straight at the shop, the artist or the taxi it is about.
 */
class Short extends Model
{
    use SoftDeletes;

    public const VISIBILITY_PUBLIC = 'public';

    public const VISIBILITY_FOLLOWERS = 'followers';

    public const VISIBILITY_PRIVATE = 'private';

    public const VISIBILITIES = [
        self::VISIBILITY_PUBLIC,
        self::VISIBILITY_FOLLOWERS,
        self::VISIBILITY_PRIVATE,
    ];

    protected $fillable = [
        'user_id',
        'caption',
        'topic',
        'tags',
        'video_path',
        'video_mime',
        'video_size',
        'duration_seconds',
        'width',
        'height',
        'poster_path',
        'visibility',
        'allow_comments',
        'is_featured',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'video_size' => 'integer',
            'duration_seconds' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'views_count' => 'integer',
            'likes_count' => 'integer',
            'comments_count' => 'integer',
            'shares_count' => 'integer',
            'allow_comments' => 'boolean',
            'is_featured' => 'boolean',
            'hidden_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, self>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return HasMany<ShortLike>
     */
    public function likes(): HasMany
    {
        return $this->hasMany(ShortLike::class);
    }

    /**
     * @return HasMany<ShortComment>
     */
    public function comments(): HasMany
    {
        return $this->hasMany(ShortComment::class);
    }

    /**
     * @return HasMany<ShortViewEvent>
     */
    public function viewEvents(): HasMany
    {
        return $this->hasMany(ShortViewEvent::class);
    }

    public function scopeFromCreator(Builder $query, int|User $creator): Builder
    {
        return $query->where('user_id', $creator instanceof User ? $creator->id : $creator);
    }

    /**
     * Rows the cross-app search may index: a hidden or deleted clip must not surface
     * under somebody's name search even while moderation still holds it.
     */
    public function scopeSearchable(Builder $query): Builder
    {
        return $query->where('visibility', self::VISIBILITY_PUBLIC)->whereNull('hidden_at');
    }

    public function scopeBefore(Builder $query, ?int $beforeId): Builder
    {
        return $beforeId === null || $beforeId <= 0 ? $query : $query->where('id', '<', $beforeId);
    }

    public function isHidden(): bool
    {
        return $this->hidden_at !== null;
    }

    public function isOwnedBy(User $user): bool
    {
        return (int) $this->user_id === (int) $user->id;
    }

    public function isVertical(): bool
    {
        return $this->width !== null && $this->height !== null && $this->height > $this->width;
    }

    /**
     * The clip that trends, trends because people stayed. Completion-weighted views
     * keep the feed honest without a recommendation pipeline.
     */
    public function popularity(): int
    {
        return (int) ($this->likes_count * 3 + $this->comments_count * 2 + $this->views_count);
    }

    public function hashtags(): array
    {
        if (filled($this->tags)) {
            return array_values((array) $this->tags);
        }

        preg_match_all('/#([\p{L}\p{N}\p{M}_]{2,30})/u', (string) $this->caption, $matches);

        return array_values(array_unique($matches[1] ?? []));
    }

    public static function extractTags(string $caption): array
    {
        preg_match_all('/#([\p{L}\p{N}\p{M}_]{2,30})/u', $caption, $matches);

        return array_values(array_slice(array_unique($matches[1] ?? []), 0, 12));
    }
}
