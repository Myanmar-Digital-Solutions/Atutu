<?php

namespace App\Modules\Awards\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Evidence a reviewer was asked to believe an entry by.
 *
 * A file is stored as a path on a disk rather than a public URL, because the whole point of
 * evidence is that a claimant cannot read somebody else's. `field` names the required slot
 * the file answers, which is what lets the console say "proof_of_release is missing"
 * instead of making a reviewer count attachments against a schema by hand.
 */
class AwardApplicationDocument extends Model
{
    public const KIND_IMAGE = 'image';

    public const KIND_DOCUMENT = 'document';

    public const KIND_LINK = 'link';

    public const KINDS = [
        self::KIND_IMAGE,
        self::KIND_DOCUMENT,
        self::KIND_LINK,
    ];

    public const SCAN_PENDING = 'pending';

    public const SCAN_CLEAN = 'clean';

    public const SCAN_INFECTED = 'infected';

    public const SCAN_SKIPPED = 'skipped';

    public const REVIEW_AWAITING = 'awaiting';

    public const REVIEW_ACCEPTED = 'accepted';

    public const REVIEW_REJECTED = 'rejected';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'award_application_id',
        'uploaded_by',
        'field',
        'kind',
        'disk',
        'path',
        'url',
        'original_name',
        'mime',
        'size_kb',
        'checksum',
        'caption',
        'scan_status',
        'scanned_at',
        'review_state',
        'review_note',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size_kb' => 'integer',
            'scanned_at' => 'datetime',
        ];
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(AwardApplication::class, 'award_application_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function scopeForField(Builder $query, string $field): Builder
    {
        return $query->where('field', $field);
    }

    public function isStored(): bool
    {
        return $this->kind !== self::KIND_LINK && filled($this->path);
    }

    /**
     * Quarantined evidence must not be rendered to a reviewer. An infected or unscanned
     * file on a scan-enabled install is refused rather than displayed and hoped about.
     */
    public function isBlocked(): bool
    {
        return $this->scan_status === self::SCAN_INFECTED;
    }

    public function reference(): string
    {
        return (string) ($this->original_name ?: $this->caption ?: $this->url ?: 'attachment-'.$this->id);
    }
}
