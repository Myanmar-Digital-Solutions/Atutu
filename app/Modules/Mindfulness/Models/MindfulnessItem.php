<?php

namespace App\Modules\Mindfulness\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class MindfulnessItem extends Model
{
    public const TYPE_BOOK = 'book';

    public const TYPE_ARTICLE = 'article';

    public const TYPE_AUDIO = 'audio';

    public const TYPE_VIDEO = 'video';

    public const TYPE_PRACTICE = 'practice';

    public const TYPE_GUIDE = 'guide';

    public const TYPES = [
        self::TYPE_BOOK,
        self::TYPE_ARTICLE,
        self::TYPE_AUDIO,
        self::TYPE_VIDEO,
        self::TYPE_PRACTICE,
        self::TYPE_GUIDE,
    ];

    /**
     * What produced the row: the Atutu editors in the admin panel, or a user who
     * offered it to the community.
     */
    public const ORIGIN_ADMIN = 'admin';

    public const ORIGIN_COMMUNITY = 'community';

    public const ORIGINS = [
        self::ORIGIN_ADMIN,
        self::ORIGIN_COMMUNITY,
    ];

    /**
     * Review state of a community offer. Admin-entered rows are born approved and
     * only their `is_published` flag ever changes.
     */
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
    ];

    public const TOPICS = [
        'general',
        'dhamma',
        'meditation',
        'vipassana',
        'chanting',
        'loving_kindness',
        'daily_life',
    ];

    protected $fillable = [
        'type',
        'origin',
        'slug',
        'title',
        'title_myanmar',
        'teacher',
        'narrator',
        'description',
        'source_url',
        'excerpt',
        'topic',
        'language',
        'cover_path',
        'media_path',
        'media_mime',
        'media_size',
        'duration_seconds',
        'page_count',
        'is_featured',
        'is_published',
        'status',
        'published_at',
        'position',
        'play_count',
        'likes_count',
        'comment_count',
        'reviewed_by',
        'reviewed_at',
        'review_note',
        'created_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_featured' => 'boolean',
            'is_published' => 'boolean',
            'published_at' => 'datetime',
            'media_size' => 'integer',
            'duration_seconds' => 'integer',
            'page_count' => 'integer',
            'position' => 'integer',
            'play_count' => 'integer',
            'likes_count' => 'integer',
            'comment_count' => 'integer',
            'liked_by' => 'boolean',
        ];
    }

    public function hasMedia(): bool
    {
        return is_string($this->media_path) && trim($this->media_path) !== '';
    }

    public function isBook(): bool
    {
        return $this->type === self::TYPE_BOOK;
    }

    public function isGuide(): bool
    {
        return $this->type === self::TYPE_GUIDE;
    }

    public function isArticle(): bool
    {
        return $this->type === self::TYPE_ARTICLE;
    }

    public function isCommunity(): bool
    {
        return $this->origin === self::ORIGIN_COMMUNITY;
    }

    public function contributor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function likes(): HasMany
    {
        return $this->hasMany(MindfulnessItemLike::class, 'item_id');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(MindfulnessItemComment::class, 'item_id');
    }

    /**
     * `liked_by` is resolved as one subquery so a page of articles costs a single
     * statement instead of a query per row.
     */
    public function scopeWithLikedBy(Builder $query, ?User $user): Builder
    {
        if ($user === null) {
            return $query;
        }

        return $query->addSelect([
            'liked_by' => MindfulnessItemLike::query()
                ->selectRaw('COUNT(*)')
                ->whereColumn('mindfulness_item_likes.item_id', 'mindfulness_items.id')
                ->where('mindfulness_item_likes.user_id', $user->id),
        ]);
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('is_published', true);
    }

    public function scopeCommunity(Builder $query): Builder
    {
        return $query->where('origin', self::ORIGIN_COMMUNITY);
    }

    public function scopeAwaitingReview(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    public function scopeType(Builder $query, string $type): Builder
    {
        return $query->where('type', $type);
    }

    public function scopeSearch(Builder $query, string $term): Builder
    {
        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], trim($term)).'%';

        return $query->where(function (Builder $query) use ($like): void {
            $query->where('title', 'like', $like)
                ->orWhere('title_myanmar', 'like', $like)
                ->orWhere('teacher', 'like', $like)
                ->orWhere('narrator', 'like', $like)
                ->orWhere('description', 'like', $like)
                ->orWhere('slug', 'like', $like);
        });
    }

    public static function uniqueSlug(string $title, ?int $ignoreId = null): string
    {
        $base = Str::slug($title) ?: 'dhamma';
        $slug = $base;
        $suffix = 2;

        while (static::query()
            ->where('slug', $slug)
            ->when($ignoreId !== null, fn (Builder $query) => $query->whereKeyNot($ignoreId))
            ->exists()) {
            $slug = $base.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }
}
