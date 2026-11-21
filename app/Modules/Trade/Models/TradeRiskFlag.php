<?php

namespace App\Modules\Trade\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TradeRiskFlag extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_CLEARED = 'cleared';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUSES = [self::STATUS_OPEN, self::STATUS_CLEARED, self::STATUS_CONFIRMED];

    public const SEVERITY_LOW = 'low';

    public const SEVERITY_MEDIUM = 'medium';

    public const SEVERITY_HIGH = 'high';

    public const SEVERITY_CRITICAL = 'critical';

    public const SEVERITIES = [
        self::SEVERITY_LOW,
        self::SEVERITY_MEDIUM,
        self::SEVERITY_HIGH,
        self::SEVERITY_CRITICAL,
    ];

    public const SIGNAL_HIGH_VALUE = 'high_value';

    public const SIGNAL_NEW_COUNTERPARTY = 'new_counterparty';

    public const SIGNAL_UNVERIFIED_COUNTERPARTY = 'unverified_counterparty';

    public const SIGNAL_COUNTRY_MISMATCH = 'country_mismatch';

    public const SIGNAL_OPEN_DISPUTES = 'open_disputes';

    public const SIGNAL_SANCTIONS_MATCH = 'sanctions_match';

    public const SIGNAL_RAPID_REPEAT = 'rapid_repeat';

    public const SIGNALS = [
        self::SIGNAL_HIGH_VALUE,
        self::SIGNAL_NEW_COUNTERPARTY,
        self::SIGNAL_UNVERIFIED_COUNTERPARTY,
        self::SIGNAL_COUNTRY_MISMATCH,
        self::SIGNAL_OPEN_DISPUTES,
        self::SIGNAL_SANCTIONS_MATCH,
        self::SIGNAL_RAPID_REPEAT,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'subject_type',
        'subject_id',
        'organization_id',
        'signal',
        'severity',
        'status',
        'details',
        'resolved_by',
        'resolved_at',
        'resolution_note',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'details' => 'array',
            'resolved_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(TradeOrganization::class, 'organization_id');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_OPEN);
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }
}
