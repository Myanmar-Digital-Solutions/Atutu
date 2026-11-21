<?php

namespace App\Modules\Awards\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What an approved entry actually gets somebody: a certificate, a badge, points.
 *
 * Recognition is its own table rather than columns on the application because one entry can
 * earn more than one thing, and because a credential outlives the season that issued it. The
 * unique index on (application, kind) is what lets processing run twice on a retry without
 * printing two certificates or paying a bonus twice — the same reason `settled_at` exists on
 * the edition for vote revenue.
 *
 * `verification_code` exists so a claim of winning can be checked by a third party without
 * trusting a screenshot.
 */
class AwardRecognition extends Model
{
    public const KIND_CERTIFICATE = 'certificate';

    public const KIND_BADGE = 'badge';

    public const KIND_POINTS = 'points';

    public const KINDS = [
        self::KIND_CERTIFICATE,
        self::KIND_BADGE,
        self::KIND_POINTS,
    ];

    public const STATUS_ISSUED = 'issued';

    public const STATUS_REVOKED = 'revoked';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'reference_number',
        'verification_code',
        'award_application_id',
        'award_edition_id',
        'award_category_id',
        'award_nominee_id',
        'user_id',
        'kind',
        'title',
        'recipient_name',
        'issuer_name',
        'amount',
        'currency',
        'status',
        'issued_at',
        'revoked_at',
        'revoked_by',
        'metadata',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'issued_at' => 'datetime',
            'revoked_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(AwardApplication::class, 'award_application_id');
    }

    public function edition(): BelongsTo
    {
        return $this->belongsTo(AwardEdition::class, 'award_edition_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(AwardCategory::class, 'award_category_id');
    }

    public function nominee(): BelongsTo
    {
        return $this->belongsTo(AwardNominee::class, 'award_nominee_id');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function revoker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }

    public function scopeIssued(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ISSUED);
    }

    public function isRevoked(): bool
    {
        return $this->status === self::STATUS_REVOKED;
    }
}
