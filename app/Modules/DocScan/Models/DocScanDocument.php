<?php

namespace App\Modules\DocScan\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One scanned thing: a contract, a bill, an ID card, a whiteboard.
 *
 * The document is the unit a member names, shares, locks and exports. Its pages
 * carry every visual decision; the document only aggregates them so the library
 * can be listed without walking the page rows.
 *
 * `number` is what appears on a watermark and in an email subject, and it is
 * stable even when a member renames the title a dozen times.
 */
class DocScanDocument extends Model
{

    protected $table = 'docscan_documents';
    use SoftDeletes;

    public const TYPE_BILL = 'bill';

    public const TYPE_INVOICE = 'invoice';

    public const TYPE_CONTRACT = 'contract';

    public const TYPE_RECEIPT = 'receipt';

    public const TYPE_ID_CARD = 'id_card';

    public const TYPE_CERTIFICATE = 'certificate';

    public const TYPE_TAX_ROLL = 'tax_roll';

    public const TYPE_BUSINESS_CARD = 'business_card';

    public const TYPE_NOTE = 'note';

    public const TYPE_LETTER = 'letter';

    public const TYPE_WHITEBOARD = 'whiteboard';

    public const TYPE_BOOK = 'book';

    public const TYPE_SCRIPT = 'script';

    public const TYPE_PAINTING = 'painting';

    public const TYPE_OTHER = 'other';

    /**
     * Mirrors the categories CamScanner's own capture sheet offers, because those are
     * the words a member reaches for: "scan my ration card" is a credential, not a note.
     *
     * @var list<string>
     */
    public const TYPES = [
        self::TYPE_BILL,
        self::TYPE_INVOICE,
        self::TYPE_CONTRACT,
        self::TYPE_RECEIPT,
        self::TYPE_ID_CARD,
        self::TYPE_CERTIFICATE,
        self::TYPE_TAX_ROLL,
        self::TYPE_BUSINESS_CARD,
        self::TYPE_NOTE,
        self::TYPE_LETTER,
        self::TYPE_WHITEBOARD,
        self::TYPE_BOOK,
        self::TYPE_SCRIPT,
        self::TYPE_PAINTING,
        self::TYPE_OTHER,
    ];

    /** Types whose scan is the legal record of something, so quality features default on. */
    public const CREDENTIAL_TYPES = [
        self::TYPE_ID_CARD,
        self::TYPE_CERTIFICATE,
        self::TYPE_TAX_ROLL,
        self::TYPE_CONTRACT,
    ];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_READY = 'ready';

    public const STATUS_ARCHIVED = 'archived';

    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_READY, self::STATUS_ARCHIVED];

    public const SOURCE_SCAN = 'scan';

    public const SOURCE_CAMERA = 'camera';

    public const SOURCE_IMPORT = 'import';

    public const SOURCE_RECEIVED = 'received';

    public const SOURCES = [
        self::SOURCE_SCAN,
        self::SOURCE_CAMERA,
        self::SOURCE_IMPORT,
        self::SOURCE_RECEIVED,
    ];

    public const OCR_NONE = 'none';

    public const OCR_DONE = 'done';

    public const OCR_PARTIAL = 'partial';

    public const OCR_FAILED = 'failed';

    public const OCR_STATUSES = [self::OCR_NONE, self::OCR_DONE, self::OCR_PARTIAL, self::OCR_FAILED];

    /** @var list<string> */
    protected $fillable = [
        'number',
        'user_id',
        'folder_id',
        'title',
        'doc_type',
        'status',
        'source',
        'thumb_path',
        'tags',
        'is_favorite',
        'is_locked',
        'passcode_hash',
        'passcode_set_at',
        'passcode_attempts',
        'passcode_locked_until',
        'ocr_status',
        'ocr_lang',
        'ocr_chars',
        'ocr_at',
        'expires_at',
        'metadata',
    ];

    /** @var list<string> */
    protected $hidden = ['passcode_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'metadata' => 'array',
            'is_favorite' => 'boolean',
            'is_locked' => 'boolean',
            'page_count' => 'integer',
            'view_count' => 'integer',
            'download_count' => 'integer',
            'ocr_chars' => 'integer',
            'passcode_attempts' => 'integer',
            'passcode_set_at' => 'datetime',
            'passcode_locked_until' => 'datetime',
            'ocr_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function folder(): BelongsTo
    {
        return $this->belongsTo(DocScanFolder::class, 'folder_id');
    }

    public function pages(): HasMany
    {
        return $this->hasMany(DocScanPage::class, 'document_id')->orderBy('position');
    }

    public function shares(): HasMany
    {
        return $this->hasMany(DocScanShare::class, 'document_id');
    }

    public function activeShares(): HasMany
    {
        return $this->shares()->whereNull('revoked_at');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(DocScanReview::class, 'document_id');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(DocScanComment::class, 'document_id')->latest('id');
    }

    public function exports(): HasMany
    {
        return $this->hasMany(DocScanExport::class, 'document_id')->latest('id');
    }

    public function scopeFor(Builder $query, User $user): Builder
    {
        return $query->where('user_id', $user->id);
    }

    public function scopeFavorite(Builder $query): Builder
    {
        return $query->where('is_favorite', true);
    }

    /** Documents a member is expected to act on, which excludes the archive. */
    public function scopeLive(Builder $query): Builder
    {
        return $query->where('status', '!=', self::STATUS_ARCHIVED);
    }

    public function isCredential(): bool
    {
        return in_array((string) $this->doc_type, self::CREDENTIAL_TYPES, true);
    }

    public function hasPasscode(): bool
    {
        return $this->is_locked && filled($this->passcode_hash);
    }

    /** True while a wrong-passcode cooldown keeps the pages withheld. */
    public function passcodeCooling(): bool
    {
        return $this->passcode_locked_until !== null
            && $this->passcode_locked_until->isFuture();
    }

    /**
     * Whether this viewer may see the page images.
     *
     * The owner always can once the passcode is satisfied; an invited reviewer only
     * if the document was never locked, since a passcode is the member's statement
     * that the content is sensitive regardless of who is asking.
     */
    public function revealsPages(?User $viewer): bool
    {
        if ($viewer === null) {
            return false;
        }

        if ((int) $viewer->id !== (int) $this->user_id) {
            return ! $this->is_locked;
        }

        return ! $this->hasPasscode();
    }

    /**
     * What one member may do here, so the client draws its own affordances instead of
     * guessing from roles it cannot see.
     *
     * `write` follows the edit role because the server's own write guard does; a client that
     * hid the pencil from a colleague the owner *asked* to correct a page would simply leave
     * that colleague unable to do the job they were invited for. `share` stays with the owner:
     * a link hands the whole document to strangers, and that is not a delegated act.
     *
     * @return array{write: bool, share: bool, review: bool, comment: bool, destroy: bool}
     */
    public function abilitiesFor(?User $viewer): array
    {
        $owns = $viewer !== null && (int) $viewer->id === (int) $this->user_id;
        $review = $owns ? null : $this->reviewRoleFor($viewer);

        return [
            'write' => $owns || $review === DocScanReview::ROLE_EDIT,
            'share' => $owns,
            'review' => $review !== null,
            'comment' => $owns || $review !== null,
            'destroy' => $owns,
        ];
    }

    /**
     * The review role granted to a member, or null when they were never invited.
     */
    public function reviewRoleFor(?User $viewer): ?string
    {
        if ($viewer === null) {
            return null;
        }

        $review = $this->reviews
            ->firstWhere('reviewer_id', $viewer->id);

        return $review instanceof DocScanReview && $review->accepted()
            ? $review->role
            : null;
    }

    public function defaultFilter(): string
    {
        return DocScanPage::FILTER_MAGIC;
    }

    /**
     * The bytes a member is actually holding on the phone for this document.
     */
    public function processedBytes(): int
    {
        return (int) $this->pages->sum('processed_bytes');
    }
}
