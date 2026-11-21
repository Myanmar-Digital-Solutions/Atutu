<?php

namespace App\Modules\Jobs\Models;

use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One member's share of a settled crew invoice. The wallet transaction is the
 * source of truth for money; this row is the crew-level audit trail.
 */
class JobTeamEarning extends Model
{
    public const STATUS_PAID = 'paid';

    public const STATUS_EXTERNAL = 'external';

    public const STATUS_REVERSED = 'reversed';

    public const ROLE_LEAD = 'lead';

    public const ROLE_MEMBER = 'member';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'team_id',
        'engagement_id',
        'invoice_id',
        'user_id',
        'role',
        'bps',
        'amount',
        'currency',
        'status',
        'wallet_transaction_id',
        'paid_at',
        'metadata',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'bps' => 'integer',
            'amount' => 'integer',
            'paid_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(JobTeam::class, 'team_id');
    }

    public function engagement(): BelongsTo
    {
        return $this->belongsTo(JobTeamEngagement::class, 'engagement_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(HireInvoice::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class, 'wallet_transaction_id');
    }
}
