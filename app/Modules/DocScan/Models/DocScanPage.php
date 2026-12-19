<?php

namespace App\Modules\DocScan\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One side of one scanned thing, and every decision made about it.
 *
 * The page keeps two images on purpose. `original_path` is what the camera produced
 * and is never rewritten; `processed_path` is the crop-and-filter result that a PDF
 * is assembled from. Geometry, enhancement, watermark and annotations are stored as
 * JSON rather than baked once into pixels, so a member can reopen a three-year-old
 * land deed and change the crop without the second edit compounding the first.
 *
 * Because the quad is expressed in the *original* image's pixel space, the client can
 * preview a change without a round trip and the server can reproduce it byte for byte.
 */
class DocScanPage extends Model
{

    protected $table = 'docscan_pages';
    public const FILTER_NONE = 'none';

    public const FILTER_MAGIC = 'magic';

    public const FILTER_COLOR = 'color';

    public const FILTER_BLACK_WHITE = 'black_white';

    public const FILTER_GRAYSCALE = 'grayscale';

    public const FILTER_LIGHTEN = 'lighten';

    public const FILTER_DARKEN = 'darken';

    public const FILTER_BLUEPRINT = 'blueprint';

    public const FILTER_DOC_MODE = 'doc_mode';

    /**
     * Named after what a member calls them, not after the operator each one applies:
     * "Magic Colour" and "B&W" are the words on CamScanner's own strip.
     *
     * @var list<string>
     */
    public const FILTERS = [
        self::FILTER_NONE,
        self::FILTER_MAGIC,
        self::FILTER_COLOR,
        self::FILTER_DOC_MODE,
        self::FILTER_BLACK_WHITE,
        self::FILTER_GRAYSCALE,
        self::FILTER_LIGHTEN,
        self::FILTER_DARKEN,
        self::FILTER_BLUEPRINT,
    ];

    public const ANNOTATION_INK = 'ink';

    public const ANNOTATION_HIGHLIGHT = 'highlight';

    public const ANNOTATION_BOX = 'box';

    public const ANNOTATION_TEXT = 'text';

    public const ANNOTATION_STAMP = 'stamp';

    public const ANNOTATION_SIGNATURE = 'signature';

    /** @var list<string> */
    public const ANNOTATION_KINDS = [
        self::ANNOTATION_INK,
        self::ANNOTATION_HIGHLIGHT,
        self::ANNOTATION_BOX,
        self::ANNOTATION_TEXT,
        self::ANNOTATION_STAMP,
        self::ANNOTATION_SIGNATURE,
    ];

    /** @var list<int> */
    public const ROTATIONS = [0, 90, 180, 270];

    /** @var list<string> */
    protected $fillable = [
        'document_id',
        'position',
        'signature_id',
        'original_path',
        'original_mime',
        'original_bytes',
        'original_width',
        'original_height',
        'processed_path',
        'processed_mime',
        'processed_bytes',
        'width',
        'height',
        'rotation',
        'filter',
        'crop',
        'enhance',
        'watermark',
        'annotations',
        'ocr_text',
        'ocr_blocks',
        'ocr_confidence',
        'ocr_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'original_bytes' => 'integer',
            'original_width' => 'integer',
            'original_height' => 'integer',
            'processed_bytes' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'rotation' => 'integer',
            'crop' => 'array',
            'enhance' => 'array',
            'watermark' => 'array',
            'annotations' => 'array',
            'ocr_blocks' => 'array',
            'ocr_confidence' => 'integer',
            'ocr_at' => 'datetime',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(DocScanDocument::class, 'document_id');
    }

    public function signature(): BelongsTo
    {
        return $this->belongsTo(DocScanSignature::class, 'signature_id');
    }

    /** The image worth showing: the enhanced one once it exists, the raw photo until then. */
    public function displayPath(): string
    {
        return $this->processed_path ?: $this->original_path;
    }

    public function displayMime(): string
    {
        return $this->processed_path ? (string) $this->processed_mime : (string) $this->original_mime;
    }

    public function displayBytes(): int
    {
        return $this->processed_bytes > 0 ? (int) $this->processed_bytes : (int) $this->original_bytes;
    }

    /**
     * The four corners in the original's pixel space, top-left first and clockwise.
     *
     * Falls back to the full frame so a page uploaded without a drawn quad still
     * renders, which is the common case for an imported photo.
     *
     * @return list<array{x: float, y: float}>
     */
    public function quad(): array
    {
        $corners = $this->crop['quad'] ?? null;

        if (! is_array($corners) || count($corners) !== 4) {
            $width = max(1, (int) $this->original_width);
            $height = max(1, (int) $this->original_height);

            return [
                ['x' => 0.0, 'y' => 0.0],
                ['x' => (float) $width, 'y' => 0.0],
                ['x' => (float) $width, 'y' => (float) $height],
                ['x' => 0.0, 'y' => (float) $height],
            ];
        }

        return array_map(static fn ($corner): array => [
            'x' => round((float) ($corner['x'] ?? 0), 2),
            'y' => round((float) ($corner['y'] ?? 0), 2),
        ], array_values($corners));
    }

    /** True once the member has drawn a quad, which is what makes "auto-cropped" knowable. */
    public function isCropped(): bool
    {
        return is_array($this->crop['quad'] ?? null) && count((array) $this->crop['quad']) === 4;
    }

    /**
     * Rotation normalised to the four allowed quarter turns.
     */
    public function normalizedRotation(): int
    {
        return ((int) $this->rotation) % 360;
    }

    public function hasAnnotations(): bool
    {
        return ($this->annotations === null ? 0 : count($this->annotations)) > 0;
    }

    /**
     * Whether the enhancement pipeline still needs to run for this page.
     *
     * A client that processed the page itself sets `processed_path` before uploading,
     * and the server leaves those bytes alone rather than degrading them a second time.
     */
    public function needsProcessing(): bool
    {
        return blank($this->processed_path);
    }

    public function isOcred(): bool
    {
        return $this->ocr_at !== null && filled($this->ocr_text);
    }
}
