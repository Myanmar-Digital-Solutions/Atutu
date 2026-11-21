<?php

namespace App\Modules\Invoices\Adapters;

use App\Modules\BusinessAccounts\Models\BusinessAddonPurchase;
use App\Modules\Invoices\Support\InvoiceDocument;
use App\Modules\Users\Models\User;

class BusinessAddonAdapter extends AbstractInvoiceAdapter
{
    public function key(): string
    {
        return 'business_addon';
    }

    public function label(): string
    {
        return 'Business add-ons';
    }

    public function listFor(User $user): array
    {
        return BusinessAddonPurchase::query()
            ->with('addon')
            ->where('user_id', $user->id)
            ->where(fn ($query) => $query->where('price_paid', '>', 0)->orWhereNotNull('payment_id'))
            ->latest('id')
            ->limit($this->limit())
            ->get()
            ->map(fn (BusinessAddonPurchase $purchase) => $this->toDocument($purchase, $user))
            ->all();
    }

    public function findFor(User $user, string $id): ?InvoiceDocument
    {
        $purchase = BusinessAddonPurchase::query()
            ->with('addon')
            ->where('user_id', $user->id)
            ->whereKey((int) $id)
            ->first();

        return $purchase === null ? null : $this->toDocument($purchase, $user);
    }

    private function toDocument(BusinessAddonPurchase $purchase, User $user): InvoiceDocument
    {
        $addon = $purchase->addon?->name ?? 'Business add-on';

        return $this->document(
            service: $this->key(),
            serviceLabel: $this->label(),
            id: (int) $purchase->id,
            number: 'ADD-'.str_pad((string) $purchase->id, 6, '0', STR_PAD_LEFT),
            status: 'paid',
            title: $addon,
            description: 'Business add-on purchase',
            issuedAt: $this->iso($purchase->starts_at ?? $purchase->created_at),
            paidAt: $this->iso($purchase->starts_at),
            subtotal: (int) $purchase->price_paid,
            discount: 0,
            fee: 0,
            total: (int) $purchase->price_paid,
            currency: (string) $purchase->currency,
            items: [$this->item($addon, (int) $purchase->price_paid)],
            user: $user,
            meta: [
                'purchase_status' => $purchase->status,
                'starts_at' => $this->iso($purchase->starts_at),
                'ends_at' => $this->iso($purchase->ends_at),
                'payment_id' => $purchase->payment_id,
            ],
        );
    }
}
