<?php

namespace App\Modules\Legal\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One piece of work a lawyer holds for one client.
 *
 * The matter is the record the profession actually keeps: what the case is, where
 * it is heard, what was charged and how it ended. Everything else in the module —
 * notes, hearings, filings — hangs off it as a dated update.
 */
class LegalMatter extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_HEARING = 'hearing';

    public const STATUS_SETTLED = 'settled';

    public const STATUS_JUDGED = 'judged';

    public const STATUS_WITHDRAWN = 'withdrawn';

    public const STATUS_CLOSED = 'closed';

    public const STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_HEARING,
        self::STATUS_SETTLED,
        self::STATUS_JUDGED,
        self::STATUS_WITHDRAWN,
        self::STATUS_CLOSED,
    ];

    /** A matter that has reached its end and needs no further work. */
    public const FINAL_STATUSES = [
        self::STATUS_SETTLED,
        self::STATUS_JUDGED,
        self::STATUS_WITHDRAWN,
        self::STATUS_CLOSED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'number',
        'lawyer_id',
        'client_id',
        'kind',
        'title',
        'summary',
        'forum',
        'court_case_number',
        'fee',
        'currency',
        'fee_escrowed_at',
        'fee_transaction_id',
        'fee_released_at',
        'fee_refunded_at',
        'status',
        'outcome',
        'updates_count',
        'opened_at',
        'closed_at',
        'metadata',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fee' => 'integer',
            'fee_escrowed_at' => 'datetime',
            'fee_released_at' => 'datetime',
            'fee_refunded_at' => 'datetime',
            'updates_count' => 'integer',
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function lawyer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'lawyer_id');
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(User::class, 'client_id');
    }

    public function updates(): HasMany
    {
        return $this->hasMany(LegalUpdate::class, 'legal_matter_id')->latest('id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNotIn('status', self::FINAL_STATUSES);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(LegalCategory::class, 'kind', 'slug');
    }

    public function isOpen(): bool
    {
        return ! in_array($this->status, self::FINAL_STATUSES, true);
    }

    public function isFinal(): bool
    {
        return in_array($this->status, self::FINAL_STATUSES, true);
    }

    public function requiresCourt(): bool
    {
        return LegalCategory::requiresCourt((string) $this->kind);
    }

    /** The retainer is held by the platform, neither spent back nor paid out. */
    public function hasHeldFee(): bool
    {
        return $this->fee > 0
            && $this->fee_escrowed_at !== null
            && $this->fee_released_at === null
            && $this->fee_refunded_at === null;
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_OPEN => 'Opened',
            self::STATUS_HEARING => 'Awaiting hearing',
            self::STATUS_SETTLED => 'Settled',
            self::STATUS_JUDGED => 'Judged',
            self::STATUS_WITHDRAWN => 'Withdrawn',
            self::STATUS_CLOSED => 'Closed',
            default => ucfirst((string) $this->status),
        };
    }

    /**
     * Either side may write in the diary; filing, hearings and the closing entry
     * belong to the lawyer holding the matter.
     *
     * @return array{log: bool, schedule: bool, close: bool}
     */
    public function abilitiesFor(?User $viewer): array
    {
        $isLawyer = $viewer !== null && (int) $viewer->id === (int) $this->lawyer_id;
        $runs = ! $this->isFinal();

        return [
            'log' => $runs && ($isLawyer || ($viewer !== null && (int) $viewer->id === (int) $this->client_id)),
            'schedule' => $isLawyer && $runs,
            'close' => $isLawyer && $runs,
        ];
    }
}
