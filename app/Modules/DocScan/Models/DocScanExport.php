<?php

namespace App\Modules\DocScan\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A file that was built from a document and handed over.
 *
 * Exports are rows rather than throwaway responses so a member can re-download a PDF
 * they made yesterday without paying for the render twice, and so a failed build has a
 * place to say why. Each row owns its own bytes and expires on its own.
 */
class DocScanExport extends Model
{

    protected $table = 'docscan_exports';
    public const KIND_PDF = 'pdf';

    public const KIND_JPEG = 'jpeg';

    public const KIND_TEXT = 'txt';

    public const KIND_ARCHIVE = 'zip';

    /** @var list<string> */
    public const KINDS = [self::KIND_PDF, self::KIND_JPEG, self::KIND_TEXT, self::KIND_ARCHIVE];

    public const STATUS_PENDING = 'pending';

    public const STATUS_READY = 'ready';

    public const STATUS_FAILED = 'failed';

    /** @var list<string> */
    protected $fillable = [
        'document_id',
        'user_id',
        'kind',
        'disk',
        'path',
        'mime',
        'filename',
        'status',
        'options',
        'error',
        'expires_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'options' => 'array',
            'bytes' => 'integer',
            'expires_at' => 'datetime',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(DocScanDocument::class, 'document_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function scopeReady(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_READY);
    }

    public function isReadable(): bool
    {
        if ($this->status !== self::STATUS_READY) {
            return false;
        }

        return $this->expires_at === null || $this->expires_at->isFuture();
    }
}
