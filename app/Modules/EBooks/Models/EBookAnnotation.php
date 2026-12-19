<?php

namespace App\Modules\EBooks\Models;

use App\Modules\Shop\Models\Product;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a reader leaves in a book: a place they may want to return to, a sentence they
 * underlined, and a note of their own. One table for three kinds because the reader writes
 * all three from the same gesture menu, and a shelf of three lists would split one
 * passage across them.
 *
 * `page` is a printed page for a PDF, `locator` is an EPUB content anchor, and
 * `episode_id` points at serial text — a bookmark has to survive all three, so the row
 * carries whichever the file format actually has.
 */
class EBookAnnotation extends Model
{
    public const KIND_BOOKMARK = 'bookmark';

    public const KIND_HIGHLIGHT = 'highlight';

    public const KIND_NOTE = 'note';

    public const KINDS = [self::KIND_BOOKMARK, self::KIND_HIGHLIGHT, self::KIND_NOTE];

    protected $table = 'ebook_annotations';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'product_id',
        'episode_id',
        'kind',
        'page',
        'locator',
        'quote',
        'content',
        'color',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'page' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function episode(): BelongsTo
    {
        return $this->belongsTo(EBookEpisode::class, 'episode_id');
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeKind(Builder $query, string $kind): Builder
    {
        return $query->where('kind', $kind);
    }

    /**
     * Where the mark sits, in whatever unit the file speaks — used for sorting a list of
     * marks the way a reader would expect to find them.
     */
    public function position(): int
    {
        return (int) ($this->page ?? $this->episode_id ?? 0);
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return [
            'id' => (int) $this->id,
            'product_id' => (int) $this->product_id,
            'episode_id' => $this->episode_id === null ? null : (int) $this->episode_id,
            'kind' => $this->kind,
            'page' => $this->page === null ? null : (int) $this->page,
            'locator' => $this->locator,
            'quote' => $this->quote,
            'content' => $this->content,
            'color' => $this->color,
            'created_at' => optional($this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
