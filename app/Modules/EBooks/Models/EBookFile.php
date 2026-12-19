<?php

namespace App\Modules\EBooks\Models;

use App\Modules\Shop\Models\Product;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One artefact of a title. A Myanmar reader expects the same book as an EPUB for the
 * in-app reader, a PDF for print and, for the audio titles, one file per part — so a
 * title carries several files and `products.digital_path`, which holds exactly one,
 * cannot describe that.
 */
class EBookFile extends Model
{
    public const KIND_PDF = 'pdf';

    public const KIND_EPUB = 'epub';

    public const KIND_AUDIO = 'audio';

    public const KIND_SAMPLE = 'sample';

    public const KINDS = [self::KIND_PDF, self::KIND_EPUB, self::KIND_AUDIO, self::KIND_SAMPLE];

    protected $table = 'ebook_files';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'product_id',
        'kind',
        'path',
        'file_name',
        'mime',
        'size_kb',
        'pages',
        'duration_seconds',
        'label',
        'language',
        'position',
        'is_primary',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size_kb' => 'integer',
            'pages' => 'integer',
            'duration_seconds' => 'integer',
            'position' => 'integer',
            'is_primary' => 'boolean',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function isAudio(): bool
    {
        return $this->kind === self::KIND_AUDIO;
    }

    /**
     * The reader opens EPUB and PDF in place; an audio part plays, it does not open.
     */
    public function isReadable(): bool
    {
        return in_array($this->kind, [self::KIND_PDF, self::KIND_EPUB, self::KIND_SAMPLE], true);
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return [
            'id' => (int) $this->id,
            'kind' => $this->kind,
            'label' => $this->label,
            'file_name' => $this->file_name,
            'mime' => $this->mime,
            'size_kb' => $this->size_kb === null ? null : (int) $this->size_kb,
            'pages' => $this->pages === null ? null : (int) $this->pages,
            'duration_seconds' => $this->duration_seconds === null ? null : (int) $this->duration_seconds,
            'language' => $this->language,
            'position' => (int) $this->position,
            'primary' => (bool) $this->is_primary,
        ];
    }
}
