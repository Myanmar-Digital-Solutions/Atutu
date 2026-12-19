<?php

namespace App\Modules\Wallet\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class WalletTransaction extends Model
{
    public const TYPE_CREDIT = 'credit';

    public const TYPE_DEBIT = 'debit';

    public const REASON_TOPUP = 'topup';

    public const REASON_PURCHASE = 'purchase';

    public const REASON_REFUND = 'refund';

    public const REASON_ADJUSTMENT = 'adjustment';

    public const REASON_PAYOUT = 'payout';

    public const REASON_PAYOUT_REFUND = 'payout_refund';

    public const REASON_TRANSFER_OUT = 'transfer_out';

    public const REASON_TRANSFER_IN = 'transfer_in';

    public const REASON_TRANSFER_REFUND = 'transfer_refund';

    public const REASON_QR_PAYMENT = 'qr_payment';

    public const REASON_QR_RECEIVE = 'qr_receive';

    public const REASON_RED_PACKET_OUT = 'red_packet_out';

    public const REASON_RED_PACKET_IN = 'red_packet_in';

    public const REASON_RED_PACKET_REFUND = 'red_packet_refund';

    public const REASON_VENDOR_SALE = 'vendor_sale';

    public const REASON_ROYALTY_EARNING = 'royalty_earning';

    public const REASON_ROYALTY_REVERSAL = 'royalty_reversal';

    public const REASON_EBOOK_RENTAL_EARNING = 'ebook_rental_earning';

    public const REASON_EBOOK_RENTAL_REVERSAL = 'ebook_rental_reversal';

    public const REASON_VENDOR_REVERSAL = 'vendor_reversal';

    public const REASON_RESELLER_EARNING = 'reseller_earning';

    public const REASON_RESELLER_REVERSAL = 'reseller_reversal';

    public const REASON_MEMBERSHIP = 'membership';

    public const REASON_MEMBERSHIP_PRORATION = 'membership_proration';

    public const REASON_MEMBERSHIP_REFUND = 'membership_refund';

    public const REASON_BUSINESS_ACCOUNT = 'business_account';

    public const REASON_BUSINESS_ADDON = 'business_addon';

    public const REASON_BUSINESS_PRORATION = 'business_proration';

    public const REASON_SUITE_PLAN = 'suite_plan';

    public const REASON_SELLER_REGISTRATION = 'seller_registration';

    public const REASON_JOB_POSTING = 'job_posting';

    public const REASON_JOB_RENEWAL = 'job_renewal';

    public const REASON_JOB_FEATURE = 'job_feature';

    public const REASON_JOB_REFERRAL_REWARD = 'job_referral_reward';

    public const REASON_PLATFORM_FEE = 'platform_fee';

    public const REASON_PLATFORM_FEE_REVERSAL = 'platform_fee_reversal';

    public const REASON_DONATION = 'donation';

    public const REASON_DONATION_REFUND = 'donation_refund';

    public const REASON_AD_PURCHASE = 'ad_purchase';

    public const REASON_AD_REFUND = 'ad_refund';

    public const REASON_COURSE_PURCHASE = 'course_purchase';

    public const REASON_COURSE_EARNING = 'course_earning';

    public const REASON_COURSE_FEE = 'course_fee';

    public const REASON_SAVINGS_DEPOSIT = 'savings_deposit';

    public const REASON_SAVINGS_WITHDRAWAL = 'savings_withdrawal';

    public const REASON_SAVINGS_INTEREST = 'savings_interest';

    public const REASON_TAXI_FARE = 'taxi_fare';

    public const REASON_TAXI_EARNING = 'taxi_earning';

    public const REASON_TAXI_FEE = 'taxi_fee';

    public const REASON_TAXI_CANCELLATION = 'taxi_cancellation';

    public const REASON_TAXI_COMPENSATION = 'taxi_compensation';

    public const REASON_TAXI_COMMISSION = 'taxi_commission';

    public const REASON_TAXI_REFUND = 'taxi_refund';

    public const REASON_TAXI_TIP = 'taxi_tip';

    public const REASON_HIRE_FARE = 'hire_fare';

    public const REASON_HIRE_EARNING = 'hire_earning';

    public const REASON_HIRE_COMMISSION = 'hire_commission';

    public const REASON_HIRE_REFUND = 'hire_refund';

    public const REASON_HIRE_POSTING = 'hire_posting';

    public const REASON_HIRE_POSTING_REFUND = 'hire_posting_refund';

    public const REASON_BILL_PAYMENT = 'bill_payment';

    public const REASON_TRADE_ESCROW_FUND = 'trade_escrow_fund';

    public const REASON_TRADE_ESCROW_RELEASE = 'trade_escrow_release';

    public const REASON_TRADE_ESCROW_REFUND = 'trade_escrow_refund';

    public const REASON_TRADE_COMMISSION = 'trade_commission';

    public const REASON_POINTBID_LISTING = 'pointbid_listing';

    public const REASON_POINTBID_PURCHASE = 'pointbid_purchase';

    public const REASON_POINTBID_SALE = 'pointbid_sale';

    public const REASON_POINTBID_COMMISSION = 'pointbid_commission';

    public const REASON_POINTBID_REFUND = 'pointbid_refund';

    public const REASON_POINTBID_SALE_REVERSAL = 'pointbid_sale_reversal';

    public const REASON_GATEWAY_CAPTURE = 'gateway_capture';

    public const REASON_MUSIC_TIP_OUT = 'music_tip_out';

    public const REASON_MUSIC_TIP_IN = 'music_tip_in';

    public const REASON_MUSIC_ROYALTY = 'music_royalty';

    public const REASON_STAY_PAYMENT = 'stay_payment';

    public const REASON_STAY_REFUND = 'stay_refund';

    public const REASON_STAY_EARNING = 'stay_earning';

    public const REASON_STAY_FEE = 'stay_fee';

    public const REASON_TICKET_PAYMENT = 'ticket_payment';

    public const REASON_TICKET_REFUND = 'ticket_refund';

    public const REASON_TICKET_EARNING = 'ticket_earning';

    public const REASON_TICKET_FEE = 'ticket_fee';

    public const REASON_AWARD_VOTE = 'award_vote';

    public const REASON_AWARD_VOTE_REFUND = 'award_vote_refund';

    public const REASON_AWARD_EARNING = 'award_earning';

    public const REASON_AWARD_FEE = 'award_fee';

    public const REASON_DINING_PAYMENT = 'dining_payment';

    public const REASON_DINING_REFUND = 'dining_refund';

    public const REASON_DINING_EARNING = 'dining_earning';

    public const REASON_DINING_FEE = 'dining_fee';

    public const REASON_CINEMA_PAYMENT = 'cinema_payment';

    public const REASON_CINEMA_REFUND = 'cinema_refund';

    public const REASON_CINEMA_EARNING = 'cinema_earning';

    public const REASON_CINEMA_FEE = 'cinema_fee';

    public const REASON_TOUR_PAYMENT = 'tour_payment';

    public const REASON_TOUR_REFUND = 'tour_refund';

    public const REASON_TOUR_EARNING = 'tour_earning';

    public const REASON_TOUR_FEE = 'tour_fee';

    public const REASON_WELLNESS_PAYMENT = 'wellness_payment';

    public const REASON_WELLNESS_REFUND = 'wellness_refund';

    public const REASON_WELLNESS_EARNING = 'wellness_earning';

    public const REASON_WELLNESS_FEE = 'wellness_fee';

    public const REASON_FOUND_LOST_REWARD_ESCROW = 'found_lost_reward_escrow';

    public const REASON_FOUND_LOST_REWARD_PAID = 'found_lost_reward_paid';

    public const REASON_FOUND_LOST_REWARD_REFUND = 'found_lost_reward_refund';

    public const REASON_LEGAL_FEE_ESCROW = 'legal_fee_escrow';

    public const REASON_LEGAL_FEE_PAID = 'legal_fee_paid';

    public const REASON_LEGAL_FEE_REFUND = 'legal_fee_refund';

    public const REASON_TEAM_EARNING = 'team_earning';

    public const REASON_TEAM_EARNING_REVERSAL = 'team_earning_reversal';

    public const REASON_GIG_ESCROW = 'gig_escrow';

    public const REASON_GIG_EARNING = 'gig_earning';

    public const REASON_GIG_REFUND = 'gig_refund';

    public const REASON_SHORT_TIP_OUT = 'short_tip_out';

    public const REASON_SHORT_TIP_IN = 'short_tip_in';

    public const REASON_SHORT_PLAY_BONUS = 'short_play_bonus';

    public const REASON_CLOUD_STORAGE = 'cloud_storage';

    public const REASON_CLOUD_STORAGE_RENEWAL = 'cloud_storage_renewal';

    public const REASON_CLOUD_STORAGE_REFUND = 'cloud_storage_refund';

    /*
     * Diamonds are the one Mate movement that touches ATT, and there is deliberately no
     * mate_diamonds_out beside it: a social currency that could be withdrawn would turn
     * every party room into a money market.
     */
    public const REASON_MATE_DIAMONDS = 'mate_diamonds';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'wallet_id',
        'user_id',
        'entry_group',
        'counterparty_wallet_id',
        'type',
        'reason',
        'amount',
        'currency',
        'reverses_transaction_id',
        'balance_after',
        'reference_type',
        'reference_id',
        'description',
        'metadata',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'balance_after' => 'integer',
            'metadata' => 'array',
        ];
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reference(): MorphTo
    {
        return $this->morphTo();
    }

    public function counterpartyWallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class, 'counterparty_wallet_id');
    }

    public function scopeOnUserWallets(Builder $query): Builder
    {
        return $query->whereIn(
            'wallet_id',
            Wallet::query()->where('type', Wallet::TYPE_USER)->select('id'),
        );
    }
}
