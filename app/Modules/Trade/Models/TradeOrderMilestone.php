<?php

namespace App\Modules\Trade\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TradeOrderMilestone extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_DUE = 'due';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_WAIVED = 'waived';

    public const STATUS_OVERDUE = 'overdue';

    public const KEYS = ['deposit', 'sample', 'production', 'inspection', 'shipping', 'delivery', 'custom'];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_id',
        'sequence',
        'milestone_key',
        'title',
        'percent_bps',
        'amount',
        'due_at',
        'status',
        'completed_at',
        'completed_by',
        'evidence',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'percent_bps' => 'integer',
            'amount' => 'integer',
            'due_at' => 'datetime',
            'completed_at' => 'datetime',
            'evidence' => 'array',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(TradeOrder::class, 'order_id');
    }

    public function completer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    public function isDone(): bool
    {
        return in_array($this->status, [self::STATUS_COMPLETED, self::STATUS_WAIVED], true);
    }
}
