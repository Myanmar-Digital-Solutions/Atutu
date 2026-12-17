<?php

namespace App\Modules\Shop\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class BookShelf extends Model
{
    public const KIND_MANUAL = 'manual';

    public const KIND_CATEGORY = 'category';

    public const KIND_AUTHOR = 'author';

    public const KIND_TAG = 'tag';

    public const KIND_FREE = 'free';

    public const KIND_NEWEST = 'newest';

    public const KIND_POPULAR = 'popular';

    /**
     * @var list<string>
     */
    public const KINDS = [
        self::KIND_MANUAL,
        self::KIND_CATEGORY,
        self::KIND_AUTHOR,
        self::KIND_TAG,
        self::KIND_FREE,
        self::KIND_NEWEST,
        self::KIND_POPULAR,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'name_my',
        'slug',
        'blurb',
        'kind',
        'reference',
        'item_limit',
        'position',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'item_limit' => 'integer',
            'position' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * A shelf is addressed by the slug the front page was rendered with, so a reader's
     * link survives an admin reordering the rails.
     */
    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true)->orderBy('position')->orderBy('id');
    }

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'book_shelf_product', 'book_shelf_id', 'product_id')
            ->withPivot('position')
            ->withTimestamps()
            ->orderBy('book_shelf_product.position')
            ->orderByDesc('products.id');
    }

    public function isCurated(): bool
    {
        return $this->kind === self::KIND_MANUAL;
    }
}
