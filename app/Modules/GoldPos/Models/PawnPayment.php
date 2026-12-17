<?php

namespace App\Modules\GoldPos\Models;

use App\Modules\Accounting\Models\Journal;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Money that moved against a pawn: interest paid, principal paid back, or the fee
 * for another month on the terms.
 *
 * The row keeps the interest that was still outstanding when it was paid, so a
 * customer's claim that they paid everything can be answered from the book
 * itself, a year later, without anyone reconstructing what was charged.
 */
class PawnPayment extends Model
{
    public const KIND_INTEREST = 'interest';

    public const KIND_PRINCIPAL = 'principal';

    public const KIND_RENEWAL_FEE = 'renewal_fee';

    public const KINDS = [self::KIND_INTEREST, self::KIND_PRINCIPAL, self::KIND_RENEWAL_FEE];

    public const PAYMENT_METHODS = ['cash', 'bank', 'wallet', 'card'];

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'gold_pos_pawn_payments';

    protected $fillable = [
        'workspace_id',
        'pawn_id',
        'kind',
        'amount',
        'interest_outstanding',
        'occurred_on',
        'payment_method',
        'note',
        'journal_id',
        'actor_member_id',
    ];

    protected function casts(): array
    {
        return [
            'occurred_on' => 'date',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function pawn(): BelongsTo
    {
        return $this->belongsTo(Pawn::class, 'pawn_id');
    }

    public function journal(): BelongsTo
    {
        return $this->belongsTo(Journal::class, 'journal_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(SuiteMember::class, 'actor_member_id');
    }
}
