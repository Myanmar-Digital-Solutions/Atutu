<?php

namespace App\Modules\Savings\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SavingsAccount extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_MATURED = 'matured';

    public const STATUS_CLOSED = 'closed';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_MATURED,
        self::STATUS_CLOSED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'number',
        'user_id',
        'savings_plan_id',
        'name',
        'status',
        'principal',
        'interest_accrued',
        'interest_paid',
        'total_deposited',
        'interest_remainder',
        'interest_basis',
        'interest_bps',
        'term_days',
        'currency',
        'opened_at',
        'maturity_at',
        'last_accrued_at',
        'closed_at',
        'metadata',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'principal' => 'integer',
            'interest_accrued' => 'integer',
            'interest_paid' => 'integer',
            'total_deposited' => 'integer',
            'interest_remainder' => 'integer',
            'interest_bps' => 'integer',
            'term_days' => 'integer',
            'opened_at' => 'datetime',
            'maturity_at' => 'datetime',
            'last_accrued_at' => 'datetime',
            'closed_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SavingsPlan::class, 'savings_plan_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(SavingsTransaction::class);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function isMatured(): bool
    {
        return $this->status === self::STATUS_MATURED;
    }

    public function isClosed(): bool
    {
        return $this->status === self::STATUS_CLOSED;
    }

    public function isFlexi(): bool
    {
        return $this->interest_basis === SavingsPlan::BASIS_ANNUAL;
    }

    public function balance(): int
    {
        return (int) $this->principal + (int) $this->interest_accrued;
    }

    public function projectedMaturityInterest(): int
    {
        if ($this->isFlexi()) {
            return (int) $this->interest_accrued;
        }

        return intdiv((int) $this->principal * (int) $this->interest_bps, 10000);
    }
}
