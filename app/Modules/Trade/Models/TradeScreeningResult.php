<?php

namespace App\Modules\Trade\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TradeScreeningResult extends Model
{
    public const STATUS_CLEAR = 'clear';

    public const STATUS_POTENTIAL = 'potential_match';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_ERROR = 'error';

    public const STATUSES = [
        self::STATUS_CLEAR,
        self::STATUS_POTENTIAL,
        self::STATUS_CONFIRMED,
        self::STATUS_ERROR,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'subject_type',
        'subject_id',
        'organization_id',
        'matched_entry_id',
        'status',
        'score',
        'screened_by',
        'screened_at',
        'metadata',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'score' => 'integer',
            'screened_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(TradeOrganization::class, 'organization_id');
    }

    public function matchedEntry(): BelongsTo
    {
        return $this->belongsTo(TradeSanctionsEntry::class, 'matched_entry_id');
    }

    public function screener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'screened_by');
    }

    public function scopeFlagged(Builder $query): Builder
    {
        return $query->whereIn('status', [self::STATUS_POTENTIAL, self::STATUS_CONFIRMED]);
    }

    public function isFlagged(): bool
    {
        return in_array($this->status, [self::STATUS_POTENTIAL, self::STATUS_CONFIRMED], true);
    }
}
