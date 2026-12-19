<?php

namespace App\Modules\Payments\Support;

use App\Modules\Ads\Models\AdCampaign;
use App\Modules\Bills\Models\BillPayment;
use App\Modules\BusinessAccounts\Models\BusinessAddonPurchase;
use App\Modules\BusinessAccounts\Models\BusinessSubscription;
use App\Modules\Cloud\Models\CloudSubscription;
use App\Modules\Donations\Models\Donation;
use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Learning\Models\CourseEnrollment;
use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\Memberships\Models\MembershipSubscription;
use App\Modules\Payments\Models\Payment;
use App\Modules\PointBid\Models\PointBidPrivateTransaction;
use App\Modules\Shop\Models\Order;
use App\Modules\Subscriptions\Models\SuiteSubscription;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Trade\Models\TradeOrder;

/**
 * Maps a payment to the module that owns its payable subject and to the
 * integration event partners receive when that subject settles.
 */
final class SettlementModules
{
    /**
     * Purpose metadata wins because the same subject class can be charged for
     * different reasons (for example a Shop order paid online or from wallet).
     *
     * @var array<string, array{module: string, event: string, label: string}>
     */
    private const PURPOSES = [
        'wallet_topup' => ['module' => 'wallet', 'event' => 'wallet.topup_settled', 'label' => 'Wallet top-up'],
        'order' => ['module' => 'shop', 'event' => 'order.settled', 'label' => 'Shop order'],
        'hire_me_invoice' => ['module' => 'hire', 'event' => 'hire.invoice_settled', 'label' => 'HireMe invoice'],
        'pointbid_private_transaction' => ['module' => 'pointbid', 'event' => 'pointbid.transaction_settled', 'label' => 'PointBid private sale'],
        'marketplace_listing' => ['module' => 'marketplace', 'event' => 'marketplace.listing_settled', 'label' => 'Marketplace listing'],
        'taxi_ride' => ['module' => 'taxi', 'event' => 'taxi.ride_settled', 'label' => 'Taxi ride'],
        'trade_order' => ['module' => 'trade', 'event' => 'trade.order_settled', 'label' => 'Trade order'],
        'course_enrollment' => ['module' => 'learning', 'event' => 'course.enrollment_settled', 'label' => 'Course enrolment'],
        'bill_payment' => ['module' => 'bills', 'event' => 'bill.settled', 'label' => 'Bill payment'],
        'donation' => ['module' => 'donations', 'event' => 'donation.settled', 'label' => 'Donation'],
        'membership_subscription' => ['module' => 'memberships', 'event' => 'membership.settled', 'label' => 'Membership'],
        'business_subscription' => ['module' => 'business', 'event' => 'business.subscription_settled', 'label' => 'Business subscription'],
        'business_addon' => ['module' => 'business', 'event' => 'business.addon_settled', 'label' => 'Business add-on'],
        'suite_plan' => ['module' => 'suite', 'event' => 'suite.plan_settled', 'label' => 'Business Suite plan'],
        'job_posting' => ['module' => 'jobs', 'event' => 'job.payment_settled', 'label' => 'Job posting'],
        'ad_campaign' => ['module' => 'ads', 'event' => 'ad.settled', 'label' => 'Advert campaign'],
        'delivery_parcel' => ['module' => 'delivery', 'event' => 'delivery.settled', 'label' => 'Delivery'],
        'mingalarpar_membership' => ['module' => 'mingalarpar', 'event' => 'mingalarpar.settled', 'label' => 'Mingalarpar purchase'],
        'cloud_storage' => ['module' => 'cloud', 'event' => 'cloud.quota_settled', 'label' => 'Cloud storage'],
        'cloud_storage_renewal' => ['module' => 'cloud', 'event' => 'cloud.quota_renewed', 'label' => 'Cloud storage renewal'],
    ];

    /**
     * @var array<class-string, array{module: string, event: string, label: string}>
     */
    private const SUBJECTS = [
        Order::class => ['module' => 'shop', 'event' => 'order.settled', 'label' => 'Shop order'],
        HireInvoice::class => ['module' => 'hire', 'event' => 'hire.invoice_settled', 'label' => 'HireMe invoice'],
        PointBidPrivateTransaction::class => ['module' => 'pointbid', 'event' => 'pointbid.transaction_settled', 'label' => 'PointBid private sale'],
        MarketplaceListing::class => ['module' => 'marketplace', 'event' => 'marketplace.listing_settled', 'label' => 'Marketplace listing'],
        TaxiRide::class => ['module' => 'taxi', 'event' => 'taxi.ride_settled', 'label' => 'Taxi ride'],
        TradeOrder::class => ['module' => 'trade', 'event' => 'trade.order_settled', 'label' => 'Trade order'],
        CourseEnrollment::class => ['module' => 'learning', 'event' => 'course.enrollment_settled', 'label' => 'Course enrolment'],
        BillPayment::class => ['module' => 'bills', 'event' => 'bill.settled', 'label' => 'Bill payment'],
        Donation::class => ['module' => 'donations', 'event' => 'donation.settled', 'label' => 'Donation'],
        MembershipSubscription::class => ['module' => 'memberships', 'event' => 'membership.settled', 'label' => 'Membership'],
        BusinessSubscription::class => ['module' => 'business', 'event' => 'business.subscription_settled', 'label' => 'Business subscription'],
        BusinessAddonPurchase::class => ['module' => 'business', 'event' => 'business.addon_settled', 'label' => 'Business add-on'],
        SuiteSubscription::class => ['module' => 'suite', 'event' => 'suite.plan_settled', 'label' => 'Business Suite plan'],
        JobPosting::class => ['module' => 'jobs', 'event' => 'job.payment_settled', 'label' => 'Job posting'],
        AdCampaign::class => ['module' => 'ads', 'event' => 'ad.settled', 'label' => 'Advert campaign'],
        CloudSubscription::class => ['module' => 'cloud', 'event' => 'cloud.quota_settled', 'label' => 'Cloud storage'],
    ];

    /**
     * @return array{module: string, event: string, label: string}
     */
    public static function for(Payment $payment): array
    {
        $purpose = strtolower(trim((string) data_get($payment->metadata, 'purpose', '')));

        if ($purpose !== '' && isset(self::PURPOSES[$purpose])) {
            return self::PURPOSES[$purpose];
        }

        $subject = (string) $payment->subject_type;

        if ($subject !== '' && isset(self::SUBJECTS[$subject])) {
            return self::SUBJECTS[$subject];
        }

        return [
            'module' => 'payments',
            'event' => 'payment.settled',
            'label' => 'Payment',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        $labels = [];

        foreach (self::PURPOSES as $entry) {
            $labels[$entry['module']] = $entry['label'];
        }

        return $labels;
    }
}
