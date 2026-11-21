<?php

namespace App\Modules\Wallet\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LedgerPeriod extends Model
{
    public const STATUS_CLOSED = 'closed';

    public const STATUS_VARIANCE = 'variance';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'label',
        'starts_at',
        'ends_at',
        'status',
        'total_credits',
        'total_debits',
        'trial_balance',
        'entry_count',
        'wallet_count',
        'closed_at',
        'closed_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'total_credits' => 'integer',
            'total_debits' => 'integer',
            'trial_balance' => 'integer',
            'entry_count' => 'integer',
            'wallet_count' => 'integer',
            'closed_at' => 'datetime',
        ];
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function isClosed(): bool
    {
        return $this->status === self::STATUS_CLOSED;
    }
}
