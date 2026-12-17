<?php

namespace App\Modules\HelpCenter\Models;

use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One written answer: drafted until it is fit to be read, published when the
 * business stands behind it, archived when it no longer tells the truth.
 *
 * The counts are the readers' verdict — how many found it, how many it helped.
 */
class Article extends Model
{
    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'help_articles';

    /** @var list<string> */
    protected $fillable = [
        'workspace_id',
        'category_id',
        'title',
        'slug',
        'summary',
        'body',
        'status',
        'author_member_id',
        'views',
        'helpful_count',
        'not_helpful_count',
    ];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_ARCHIVED = 'archived';

    /** @var list<string> */
    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_PUBLISHED,
        self::STATUS_ARCHIVED,
    ];

    protected function casts(): array
    {
        return [
            'published_at' => 'datetime',
            'views' => 'integer',
            'helpful_count' => 'integer',
            'not_helpful_count' => 'integer',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(SuiteMember::class, 'author_member_id');
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PUBLISHED);
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }
}
