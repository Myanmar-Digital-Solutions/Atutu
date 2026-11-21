<?php

namespace App\Modules\Invoices\Adapters;

use App\Modules\Invoices\Support\InvoiceDocument;
use App\Modules\Mingalarpar\Models\MingalarparCard;
use App\Modules\Users\Models\User;

class MingalarparCardAdapter extends AbstractInvoiceAdapter
{
    public function key(): string
    {
        return 'mingalarpar';
    }

    public function label(): string
    {
        return 'Mingalarpar';
    }

    public function listFor(User $user): array
    {
        return MingalarparCard::query()
            ->with(['offer', 'tier'])
            ->where('user_id', $user->id)
            ->where(fn ($query) => $query->where('price_paid', '>', 0)->orWhereNotNull('payment_id'))
            ->latest('id')
            ->limit($this->limit())
            ->get()
            ->map(fn (MingalarparCard $card) => $this->toDocument($card, $user))
            ->all();
    }

    public function findFor(User $user, string $id): ?InvoiceDocument
    {
        $card = MingalarparCard::query()
            ->with(['offer', 'tier'])
            ->where('user_id', $user->id)
            ->whereKey((int) $id)
            ->first();

        return $card === null ? null : $this->toDocument($card, $user);
    }

    private function toDocument(MingalarparCard $card, User $user): InvoiceDocument
    {
        $name = $card->offer?->title ?? $card->tier?->name ?? 'Mingalarpar card';
        $status = $card->status === MingalarparCard::STATUS_CANCELLED ? 'cancelled' : 'paid';

        return $this->document(
            service: $this->key(),
            serviceLabel: $this->label(),
            id: (int) $card->id,
            number: (string) ($card->card_number ?: 'MP-'.str_pad((string) $card->id, 6, '0', STR_PAD_LEFT)),
            status: $status,
            title: $name,
            description: 'Mingalarpar membership card',
            issuedAt: $this->iso($card->starts_at ?? $card->created_at),
            paidAt: $this->iso($card->starts_at),
            subtotal: (int) $card->price_paid,
            discount: 0,
            fee: 0,
            total: (int) $card->price_paid,
            currency: (string) $card->currency,
            items: [$this->item($name, (int) $card->price_paid)],
            user: $user,
            meta: [
                'card_status' => $card->status,
                'expires_at' => $this->iso($card->expires_at),
                'payment_id' => $card->payment_id,
            ],
        );
    }
}
