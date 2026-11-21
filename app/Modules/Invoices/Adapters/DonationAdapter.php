<?php

namespace App\Modules\Invoices\Adapters;

use App\Modules\Donations\Models\Donation;
use App\Modules\Invoices\Support\InvoiceDocument;
use App\Modules\Users\Models\User;

class DonationAdapter extends AbstractInvoiceAdapter
{
    public function key(): string
    {
        return 'donations';
    }

    public function label(): string
    {
        return 'Donations';
    }

    public function listFor(User $user): array
    {
        return Donation::query()
            ->with('campaign')
            ->where('user_id', $user->id)
            ->latest('id')
            ->limit($this->limit())
            ->get()
            ->map(fn (Donation $donation) => $this->toDocument($donation, $user))
            ->all();
    }

    public function findFor(User $user, string $id): ?InvoiceDocument
    {
        $donation = Donation::query()
            ->with('campaign')
            ->where('user_id', $user->id)
            ->whereKey((int) $id)
            ->first();

        return $donation === null ? null : $this->toDocument($donation, $user);
    }

    private function toDocument(Donation $donation, User $user): InvoiceDocument
    {
        $campaign = $donation->campaign?->title ?? 'Donation campaign';

        return $this->document(
            service: $this->key(),
            serviceLabel: $this->label(),
            id: (int) $donation->id,
            number: (string) $donation->reference,
            status: $donation->status === Donation::STATUS_REFUNDED ? 'refunded' : 'paid',
            title: 'Donation to '.$campaign,
            description: $donation->anonymous ? 'Anonymous donation' : null,
            issuedAt: $this->iso($donation->created_at),
            paidAt: $donation->status === Donation::STATUS_COMPLETED ? $this->iso($donation->created_at) : null,
            subtotal: (int) $donation->amount,
            discount: 0,
            fee: 0,
            total: (int) $donation->amount,
            currency: (string) $donation->currency,
            items: [$this->item($campaign, (int) $donation->amount)],
            user: $user,
            meta: [
                'campaign_id' => $donation->donation_campaign_id,
                'recurring' => $donation->recurring_plan_id !== null,
                'refunded_at' => $this->iso($donation->refunded_at),
            ],
        );
    }
}
