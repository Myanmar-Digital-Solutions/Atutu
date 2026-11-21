<?php

namespace App\Modules\Invoices\Adapters;

use App\Modules\Ads\Models\AdCampaign;
use App\Modules\Invoices\Support\InvoiceDocument;
use App\Modules\Shared\Support\MarketContext;
use App\Modules\Users\Models\User;

class AdCampaignAdapter extends AbstractInvoiceAdapter
{
    public function key(): string
    {
        return 'ads';
    }

    public function label(): string
    {
        return 'Ads';
    }

    public function listFor(User $user): array
    {
        return AdCampaign::query()
            ->where('user_id', $user->id)
            ->where('budget', '>', 0)
            ->latest('id')
            ->limit($this->limit())
            ->get()
            ->map(fn (AdCampaign $campaign) => $this->toDocument($campaign, $user))
            ->all();
    }

    public function findFor(User $user, string $id): ?InvoiceDocument
    {
        $campaign = AdCampaign::query()
            ->where('user_id', $user->id)
            ->whereKey((int) $id)
            ->first();

        return $campaign === null ? null : $this->toDocument($campaign, $user);
    }

    private function toDocument(AdCampaign $campaign, User $user): InvoiceDocument
    {
        $status = match ($campaign->status) {
            AdCampaign::STATUS_ACTIVE, AdCampaign::STATUS_PAUSED, AdCampaign::STATUS_COMPLETED => 'paid',
            AdCampaign::STATUS_CANCELLED, AdCampaign::STATUS_REJECTED => 'cancelled',
            default => 'pending',
        };

        return $this->document(
            service: $this->key(),
            serviceLabel: $this->label(),
            id: (int) $campaign->id,
            number: 'ADS-'.str_pad((string) $campaign->id, 6, '0', STR_PAD_LEFT),
            status: $status,
            title: 'Ad campaign: '.$campaign->headline,
            description: trim((string) $campaign->slot).' · '.$campaign->duration_days.' days',
            issuedAt: $this->iso($campaign->created_at),
            paidAt: $this->iso($campaign->starts_at),
            subtotal: (int) $campaign->budget,
            discount: 0,
            fee: 0,
            total: (int) $campaign->budget,
            currency: app(MarketContext::class)->currencyCode,
            items: [$this->item('Advertising budget', (int) $campaign->budget)],
            user: $user,
            meta: [
                'campaign_status' => $campaign->status,
                'spent' => (int) $campaign->spent,
                'starts_at' => $this->iso($campaign->starts_at),
                'ends_at' => $this->iso($campaign->ends_at),
            ],
        );
    }
}
