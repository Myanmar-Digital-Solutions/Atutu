<?php

namespace App\Modules\Invoices\Adapters;

use App\Modules\BusinessAccounts\Models\BusinessSubscription;
use App\Modules\Invoices\Support\InvoiceDocument;
use App\Modules\Users\Models\User;

class BusinessSubscriptionAdapter extends AbstractInvoiceAdapter
{
    public function key(): string
    {
        return 'business';
    }

    public function label(): string
    {
        return 'Business plans';
    }

    public function listFor(User $user): array
    {
        return BusinessSubscription::query()
            ->with('plan')
            ->where('user_id', $user->id)
            ->where(fn ($query) => $query->where('price_paid', '>', 0)->orWhereNotNull('payment_id'))
            ->latest('id')
            ->limit($this->limit())
            ->get()
            ->map(fn (BusinessSubscription $subscription) => $this->toDocument($subscription, $user))
            ->all();
    }

    public function findFor(User $user, string $id): ?InvoiceDocument
    {
        $subscription = BusinessSubscription::query()
            ->with('plan')
            ->where('user_id', $user->id)
            ->whereKey((int) $id)
            ->first();

        return $subscription === null ? null : $this->toDocument($subscription, $user);
    }

    private function toDocument(BusinessSubscription $subscription, User $user): InvoiceDocument
    {
        $plan = $subscription->plan?->name ?? 'Business plan';

        return $this->document(
            service: $this->key(),
            serviceLabel: $this->label(),
            id: (int) $subscription->id,
            number: 'BIZ-'.str_pad((string) $subscription->id, 6, '0', STR_PAD_LEFT),
            status: 'paid',
            title: $plan,
            description: 'Business subscription',
            issuedAt: $this->iso($subscription->starts_at ?? $subscription->created_at),
            paidAt: $this->iso($subscription->starts_at),
            subtotal: (int) $subscription->price_paid,
            discount: 0,
            fee: 0,
            total: (int) $subscription->price_paid,
            currency: (string) $subscription->currency,
            items: [$this->item($plan, (int) $subscription->price_paid)],
            user: $user,
            meta: [
                'subscription_status' => $subscription->status,
                'starts_at' => $this->iso($subscription->starts_at),
                'ends_at' => $this->iso($subscription->ends_at),
                'payment_id' => $subscription->payment_id,
            ],
        );
    }
}
