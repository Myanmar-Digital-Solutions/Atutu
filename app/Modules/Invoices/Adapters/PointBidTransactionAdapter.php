<?php

namespace App\Modules\Invoices\Adapters;

use App\Modules\Invoices\Support\InvoiceDocument;
use App\Modules\PointBid\Models\PointBidPrivateTransaction;
use App\Modules\Users\Models\User;

class PointBidTransactionAdapter extends AbstractInvoiceAdapter
{
    public function key(): string
    {
        return 'pointbid';
    }

    public function label(): string
    {
        return 'PointBid';
    }

    public function listFor(User $user): array
    {
        return PointBidPrivateTransaction::query()
            ->with('listing')
            ->where(fn ($query) => $query->where('buyer_id', $user->id)->orWhere('seller_id', $user->id))
            ->latest('id')
            ->limit($this->limit())
            ->get()
            ->map(fn (PointBidPrivateTransaction $transaction) => $this->toDocument($transaction, $user))
            ->all();
    }

    public function findFor(User $user, string $id): ?InvoiceDocument
    {
        $transaction = PointBidPrivateTransaction::query()
            ->with('listing')
            ->whereKey((int) $id)
            ->where(fn ($query) => $query->where('buyer_id', $user->id)->orWhere('seller_id', $user->id))
            ->first();

        return $transaction === null ? null : $this->toDocument($transaction, $user);
    }

    private function toDocument(PointBidPrivateTransaction $transaction, User $user): InvoiceDocument
    {
        $isBuyer = (int) $transaction->buyer_id === (int) $user->id;
        $title = $transaction->listing?->title ?? 'PointBid transaction';
        $total = (int) ($transaction->final_price ?? 0);

        $status = match ($transaction->status) {
            PointBidPrivateTransaction::STATUS_CONFIRMED => 'paid',
            PointBidPrivateTransaction::STATUS_CANCELLED => 'cancelled',
            PointBidPrivateTransaction::STATUS_EXPIRED => 'expired',
            default => 'pending',
        };

        return $this->document(
            service: $this->key(),
            serviceLabel: $this->label(),
            id: (int) $transaction->id,
            number: 'PB-'.str_pad((string) $transaction->id, 6, '0', STR_PAD_LEFT),
            status: $status,
            title: $title,
            description: 'PointBid private transaction',
            issuedAt: $this->iso($transaction->created_at),
            paidAt: $this->iso($transaction->confirmed_at),
            subtotal: $total,
            discount: 0,
            fee: 0,
            total: $total,
            currency: (string) $transaction->currency,
            items: [$this->item($title, $total)],
            user: $user,
            meta: [
                'role' => $isBuyer ? 'buyer' : 'seller',
                'transaction_status' => $transaction->status,
                'commission_amount' => $transaction->commission_amount,
            ],
        );
    }
}
