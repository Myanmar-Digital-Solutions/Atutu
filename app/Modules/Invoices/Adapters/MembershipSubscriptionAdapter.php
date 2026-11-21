<?php

namespace App\Modules\Invoices\Adapters;

use App\Modules\Invoices\Support\InvoiceDocument;
use App\Modules\Memberships\Models\MembershipSubscription;
use App\Modules\Users\Models\User;

class MembershipSubscriptionAdapter extends AbstractInvoiceAdapter
{
    public function key(): string
    {
        return 'membership';
    }

    public function label(): string
    {
        return 'Memberships';
    }

    public function listFor(User $user): array
    {
        return MembershipSubscription::query()
            ->with('plan')
            ->where('user_id', $user->id)
            ->where(fn ($query) => $query->where('price_paid', '>', 0)->orWhereNotNull('payment_id'))
            ->latest('id')
            ->limit($this->limit())
            ->get()
            ->map(fn (MembershipSubscription $subscription) => $this->toDocument($subscription, $user))
            ->all();
    }

    public function findFor(User $user, string $id): ?InvoiceDocument
    {
        $subscription = MembershipSubscription::query()
            ->with('plan')
            ->where('user_id', $user->id)
            ->whereKey((int) $id)
            ->first();

        return $subscription === null ? null : $this->toDocument($subscription, $user);
    }

    private function toDocument(MembershipSubscription $subscription, User $user): InvoiceDocument
    {
        $plan = $subscription->plan?->name ?? 'Membership plan';
        $status = $subscription->refunded_at !== null ? 'refunded' : 'paid';

        return $this->document(
            service: $this->key(),
            serviceLabel: $this->label(),
            id: (int) $subscription->id,
            number: 'MEM-'.str_pad((string) $subscription->id, 6, '0', STR_PAD_LEFT),
            status: $status,
            title: $plan,
            description: $subscription->billing_cycle !== null ? (string) $subscription->billing_cycle : null,
            issuedAt: $this->iso($subscription->starts_at ?? $subscription->created_at),
            paidAt: $this->iso($subscription->starts_at),
            subtotal: (int) ($subscription->base_price ?: $subscription->price_paid),
            discount: (int) $subscription->discount_amount,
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
