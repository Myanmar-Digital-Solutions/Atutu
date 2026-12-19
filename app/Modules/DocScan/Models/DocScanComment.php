<?php

namespace App\Modules\DocScan\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a colleague said about a scan.
 *
 * A comment is anchored, not quoted: `anchor` holds the point on the page in that page's
 * 0..1 space rather than a pixel offset, so the note still points at the same clause after
 * the member re-crops, rotates or re-filters the page. That is the difference between a
 * review tool and a screenshot with a number on it.
 *
 * When `page_id` is null the remark is about the document as a whole — "sign it and send it
 * back" — which is most of what people actually write.
 */
class DocScanComment extends Model
{

    protected $table = 'docscan_comments';
    /** @var list<string> */
    protected $fillable = [
        'document_id',
        'page_id',
        'author_id',
        'body',
        'anchor',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'anchor' => 'array',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(DocScanDocument::class, 'document_id');
    }

    public function page(): BelongsTo
    {
        return $this->belongsTo(DocScanPage::class, 'page_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function scopeForPage(Builder $query, int $pageId): Builder
    {
        return $query->where('page_id', $pageId);
    }

    public function isPinned(): bool
    {
        return $this->page_id !== null && is_array($this->anchor);
    }
}
