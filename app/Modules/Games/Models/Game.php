<?php

namespace App\Modules\Games\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * One game on Atutu's shelf: who made it, where it actually runs, and which number
 * on it is worth arguing about.
 *
 * The bytes are never Atutu's. A playable row points at the maker's own address; a
 * heritage row has no address because chinlone is played on a real lawn.
 */
class Game extends Model
{
    use SoftDeletes;

    /** Runs somewhere else; Atutu opens the door and keeps the scoreboard. */
    public const KIND_PLAYABLE = 'playable';

    /** Played with hands and feet off a screen, so the entry carries the rules. */
    public const KIND_PHYSICAL = 'physical';

    public const KINDS = [
        self::KIND_PLAYABLE,
        self::KIND_PHYSICAL,
    ];

    public const GENRE_ARCADE = 'arcade';

    public const GENRE_BOARD = 'board';

    public const GENRE_CASUAL = 'casual';

    public const GENRE_DRIVING = 'driving';

    public const GENRE_MMO = 'mmorpg';

    public const GENRE_PUZZLE = 'puzzle';

    public const GENRE_RACING = 'racing';

    public const GENRE_SIMULATION = 'simulation';

    public const GENRE_SPORTS = 'sports';

    public const GENRE_STRATEGY = 'strategy';

    public const GENRE_TRADITIONAL = 'traditional';

    public const GENRE_TRIVIA = 'trivia';

    public const GENRES = [
        self::GENRE_ARCADE,
        self::GENRE_BOARD,
        self::GENRE_CASUAL,
        self::GENRE_DRIVING,
        self::GENRE_MMO,
        self::GENRE_PUZZLE,
        self::GENRE_RACING,
        self::GENRE_SIMULATION,
        self::GENRE_SPORTS,
        self::GENRE_STRATEGY,
        self::GENRE_TRADITIONAL,
        self::GENRE_TRIVIA,
    ];

    /** Where the game actually runs, as the maker publishes it. */
    public const PLATFORMS = ['web', 'android', 'ios', 'desktop', 'offline'];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_ARCHIVED = 'archived';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_PUBLISHED,
        self::STATUS_ARCHIVED,
    ];

    protected $fillable = [
        'slug',
        'name',
        'name_myanmar',
        'tagline',
        'tagline_myanmar',
        'description',
        'description_myanmar',
        'publisher',
        'publisher_url',
        'attribution',
        'terms_url',
        'kind',
        'genre',
        'play_url',
        'android_url',
        'ios_url',
        'cover_image_url',
        'platforms',
        'languages',
        'controls',
        'age_rating',
        'released_year',
        'origin_country',
        'is_multiplayer',
        'score_metric',
        'score_label',
        'score_unit',
        'higher_is_better',
        'min_play_seconds',
        'status',
        'is_featured',
        'sort_order',
        'created_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'platforms' => 'array',
            'languages' => 'array',
            'is_multiplayer' => 'boolean',
            'higher_is_better' => 'boolean',
            'is_featured' => 'boolean',
            'min_play_seconds' => 'integer',
            'released_year' => 'integer',
            'sort_order' => 'integer',
            'plays_count' => 'integer',
        ];
    }

    /**
     * @return HasMany<GameSession, self>
     */
    public function sessions(): HasMany
    {
        return $this->hasMany(GameSession::class);
    }

    /**
     * @return HasMany<GameScore, self>
     */
    public function scores(): HasMany
    {
        return $this->hasMany(GameScore::class);
    }

    /**
     * @return BelongsTo<User, self>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PUBLISHED);
    }

    public function scopeForGenre(Builder $query, ?string $genre): Builder
    {
        return $genre === null || $genre === '' || $genre === 'all'
            ? $query
            : $query->where('genre', $genre);
    }

    public function scopeFeatured(Builder $query): Builder
    {
        return $query->published()->where('is_featured', true);
    }

    /**
     * Shelf order: an operator's `sort_order` first, then the name, so a draft that
     * was never positioned still lands somewhere predictable.
     */
    public function scopeInOrder(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('name');
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }

    /**
     * Whether this row can send a member somewhere to actually play. A heritage game
     * cannot, and pretending otherwise would put a dead button on a rules page.
     */
    public function isPlayable(): bool
    {
        return $this->kind === self::KIND_PLAYABLE && filled($this->play_url);
    }

    /**
     * Whether this game's scoreboard is worth showing. A row with no metric has no
     * number to rank, so its page must not offer a claim form.
     */
    public function hasBoard(): bool
    {
        return filled($this->score_metric);
    }

    public function acceptsClaims(): bool
    {
        return $this->hasBoard() && $this->isPlayable();
    }

    /**
     * The metric a claim is filed under: a game's own default unless the caller
     * names one this game actually keeps score of.
     */
    public function metricFor(?string $metric): string
    {
        $metric = trim((string) $metric);

        return $metric === '' ? (string) $this->score_metric : $metric;
    }

    /**
     * The operator's grace period before a score claim counts as evidence of play
     * rather than of a quick copy-and-paste.
     */
    public function minPlaySeconds(): int
    {
        return max(0, (int) $this->min_play_seconds);
    }

    public function bestScoreLine(): ?string
    {
        if ($this->score_label !== null) {
            return $this->score_label;
        }

        return $this->score_metric === null ? null : Str::headline((string) $this->score_metric);
    }

    /**
     * @return list<string>
     */
    public function platformList(): array
    {
        $listed = array_values(array_filter((array) ($this->platforms ?: [])));

        if ($listed !== []) {
            return $listed;
        }

        return $this->kind === self::KIND_PLAYABLE ? ['web'] : ['offline'];
    }

    /**
     * @return list<string>
     */
    public function languageList(): array
    {
        return array_values(array_filter((array) ($this->languages ?: [])));
    }

    public function languageLabels(): string
    {
        $labels = array_map(fn (string $code): string => match ($code) {
            'my' => 'Myanmar',
            'en' => 'English',
            default => strtoupper($code),
        }, $this->languageList());

        return implode(' · ', $labels);
    }

    public static function makeSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'game';

        return $base.'-'.Str::lower(Str::random(4));
    }
}
