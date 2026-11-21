<?php

namespace App\Modules\Invoices\Adapters;

use App\Modules\Bills\Models\BillPayment;
use App\Modules\Invoices\Support\InvoiceDocument;
use App\Modules\Users\Models\User;
use Illuminate\Support\Str;

class BillPaymentAdapter extends AbstractInvoiceAdapter
{
    public function key(): string
    {
        return 'bills';
    }

    public function label(): string
    {
        return 'Bills';
    }

    public function listFor(User $user): array
    {
        return BillPayment::query()
            ->with(['provider', 'product'])
            ->where('user_id', $user->id)
            ->latest('id')
            ->limit($this->limit())
            ->get()
            ->map(fn (BillPayment $payment) => $this->toDocument($payment, $user))
            ->all();
    }

    public function findFor(User $user, string $id): ?InvoiceDocument
    {
        $payment = BillPayment::query()
            ->with(['provider', 'product'])
            ->where('user_id', $user->id)
            ->whereKey((int) $id)
            ->first();

        return $payment === null ? null : $this->toDocument($payment, $user);
    }

    private function toDocument(BillPayment $payment, User $user): InvoiceDocument
    {
        $provider = $payment->provider?->name ?? 'Bill provider';
        $product = $payment->product?->name;
        $title = trim($provider.($product !== null ? ' · '.$product : ''));

        $status = match ($payment->status) {
            BillPayment::STATUS_PAID => 'paid',
            BillPayment::STATUS_REFUNDED => 'refunded',
            BillPayment::STATUS_FAILED => 'failed',
            default => 'pending',
        };

        $account = (string) $payment->account_number;
        $maskedAccount = strlen($account) > 4 ? str_repeat('•', max(0, strlen($account) - 4)).substr($account, -4) : $account;

        return $this->document(
            service: $this->key(),
            serviceLabel: $this->label(),
            id: (int) $payment->id,
            number: (string) $payment->reference,
            status: $status,
            title: $title,
            description: Str::title(str_replace('_', ' ', (string) $payment->kind)).' payment',
            issuedAt: $this->iso($payment->created_at),
            paidAt: $this->iso($payment->paid_at),
            subtotal: (int) $payment->amount,
            discount: 0,
            fee: (int) $payment->fee,
            total: (int) $payment->total,
            currency: (string) $payment->currency,
            items: [$this->item($title, (int) $payment->amount)],
            user: $user,
            meta: [
                'kind' => $payment->kind,
                'account' => $maskedAccount,
                'customer_name' => $payment->customer_name,
            ],
        );
    }
}
