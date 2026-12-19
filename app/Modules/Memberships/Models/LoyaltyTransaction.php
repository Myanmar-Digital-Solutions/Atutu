<?php

namespace App\Modules\Memberships\Models;

use App\Modules\Shop\Models\Order;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LoyaltyTransaction extends Model
{
    public const REASON_EARNED = 'earned';

    public const REASON_REDEEMED = 'redeemed';

    public const REASON_REFUNDED = 'refunded';

    public const REASON_REVERSED = 'reversed';

    public const REASON_ADJUSTMENT = 'adjustment';

    public const REASON_EXPIRED = 'expired';

    public const REASON_POINTBID_STAKE = 'pointbid_stake';

    public const REASON_POINTBID_PAYOUT = 'pointbid_payout';

    public const REASON_POINTBID_REFUND = 'pointbid_refund';

    public const SOURCE_ORDER = 'order';

    public const SOURCE_DONATION = 'donation';

    public const SOURCE_MEMBERSHIP = 'membership';

    public const SOURCE_MEMBERSHIP_RENEWAL = 'membership_renewal';

    public const SOURCE_WALLET_TRANSFER = 'wallet_transfer';

    public const SOURCE_WALLET_PAYMENT = 'wallet_payment';

    public const SOURCE_POINTBID_STAKE = 'pointbid_stake';

    public const SOURCE_POINTBID_PAYOUT = 'pointbid_payout';

    public const SOURCE_POINTBID_REFUND = 'pointbid_refund';

    public const SOURCE_TAXI_RIDE = 'taxi_ride';

    public const SOURCE_BILL_PAYMENT = 'bill_payment';

    public const SOURCE_DELIVERY = 'delivery';

    public const SOURCE_TRADE_ORDER = 'trade_order';

    public const SOURCE_MARKETPLACE_SALE = 'marketplace_sale';

    public const SOURCE_AD_CAMPAIGN = 'ad_campaign';

    public const SOURCE_COURSE_ENROLLMENT = 'course_enrollment';

    public const SOURCE_HIRE_INVOICE = 'hire_invoice';

    public const SOURCE_FOUND_LOST_RETURN = 'found_lost_return';

    public const SOURCE_CINEMA_TICKETS = 'cinema_tickets';

    public const SOURCE_MINDFULNESS_CONTRIBUTION = 'mindfulness_contribution';

    public const SOURCE_GAMES_SCORE = 'games_score';

    public const SOURCE_AWARD_RECOGNITION = 'award_recognition';

    public const SOURCE_REWARD_EARN = 'reward_earn';

    public const SOURCE_REWARD_OFFSET = 'reward_offset';

    public const SOURCE_REWARD_GIFT = 'reward_gift';

    public const SOURCE_REWARD_TOPUP = 'reward_topup';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'points',
        'spend_amount',
        'reason',
        'source',
        'source_id',
        'order_id',
        'note',
        'balance_after',
        'created_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'points' => 'integer',
            'spend_amount' => 'integer',
            'source_id' => 'integer',
            'balance_after' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
