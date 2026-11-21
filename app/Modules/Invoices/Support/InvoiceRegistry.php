<?php

namespace App\Modules\Invoices\Support;

use App\Modules\Invoices\Adapters\AdCampaignAdapter;
use App\Modules\Invoices\Adapters\BillPaymentAdapter;
use App\Modules\Invoices\Adapters\BusinessAddonAdapter;
use App\Modules\Invoices\Adapters\BusinessSubscriptionAdapter;
use App\Modules\Invoices\Adapters\DeliveryAdapter;
use App\Modules\Invoices\Adapters\DonationAdapter;
use App\Modules\Invoices\Adapters\HireInvoiceAdapter;
use App\Modules\Invoices\Adapters\JobPostingAdapter;
use App\Modules\Invoices\Adapters\LearningEnrollmentAdapter;
use App\Modules\Invoices\Adapters\MembershipSubscriptionAdapter;
use App\Modules\Invoices\Adapters\MingalarparCardAdapter;
use App\Modules\Invoices\Adapters\PointBidTransactionAdapter;
use App\Modules\Invoices\Adapters\ShopOrderAdapter;
use App\Modules\Invoices\Adapters\StayInvoiceAdapter;
use App\Modules\Invoices\Adapters\TaxiRideAdapter;
use App\Modules\Invoices\Adapters\TicketOrderInvoiceAdapter;
use App\Modules\Invoices\Adapters\TradeOrderAdapter;
use App\Modules\Invoices\Contracts\InvoiceAdapter;

class InvoiceRegistry
{
    /**
     * @var list<class-string<InvoiceAdapter>>
     */
    private const ADAPTERS = [
        HireInvoiceAdapter::class,
        ShopOrderAdapter::class,
        TaxiRideAdapter::class,
        BillPaymentAdapter::class,
        DonationAdapter::class,
        DeliveryAdapter::class,
        MembershipSubscriptionAdapter::class,
        LearningEnrollmentAdapter::class,
        JobPostingAdapter::class,
        BusinessSubscriptionAdapter::class,
        BusinessAddonAdapter::class,
        MingalarparCardAdapter::class,
        TradeOrderAdapter::class,
        AdCampaignAdapter::class,
        PointBidTransactionAdapter::class,
        StayInvoiceAdapter::class,
        TicketOrderInvoiceAdapter::class,
    ];

    /**
     * @var array<string, InvoiceAdapter>|null
     */
    private ?array $resolved = null;

    /**
     * @return array<string, InvoiceAdapter>
     */
    public function all(): array
    {
        if ($this->resolved !== null) {
            return $this->resolved;
        }

        $adapters = [];

        foreach (self::ADAPTERS as $class) {
            /** @var InvoiceAdapter $adapter */
            $adapter = app($class);
            $adapters[$adapter->key()] = $adapter;
        }

        return $this->resolved = $adapters;
    }

    public function get(string $service): ?InvoiceAdapter
    {
        return $this->all()[$service] ?? null;
    }

    /**
     * @return array<string, string>
     */
    public function labels(): array
    {
        $labels = [];

        foreach ($this->all() as $key => $adapter) {
            $labels[$key] = $adapter->label();
        }

        return $labels;
    }
}
