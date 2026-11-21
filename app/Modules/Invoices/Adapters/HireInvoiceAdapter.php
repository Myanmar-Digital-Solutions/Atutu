<?php

namespace App\Modules\Invoices\Adapters;

use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\Invoices\Support\InvoiceDocument;
use App\Modules\Users\Models\User;

class HireInvoiceAdapter extends AbstractInvoiceAdapter
{
    public function key(): string
    {
        return 'hire';
    }

    public function label(): string
    {
        return 'HireMe';
    }

    public function listFor(User $user): array
    {
        $invoices = HireInvoice::query()
            ->with(['serviceRequest', 'customer', 'professional'])
            ->where(fn ($query) => $query->where('customer_id', $user->id)->orWhere('professional_id', $user->id))
            ->latest('id')
            ->limit($this->limit())
            ->get();

        return $invoices->map(fn (HireInvoice $invoice) => $this->toDocument($invoice, $user))->all();
    }

    public function findFor(User $user, string $id): ?InvoiceDocument
    {
        $invoice = HireInvoice::query()
            ->with(['serviceRequest', 'customer', 'professional'])
            ->whereKey((int) $id)
            ->where(fn ($query) => $query->where('customer_id', $user->id)->orWhere('professional_id', $user->id))
            ->first();

        return $invoice === null ? null : $this->toDocument($invoice, $user);
    }

    private function toDocument(HireInvoice $invoice, User $user): InvoiceDocument
    {
        $isCustomer = (int) $invoice->customer_id === (int) $user->id;
        $counterparty = $isCustomer ? $invoice->professional : $invoice->customer;

        $items = $this->normalizeJsonItems($invoice->items ?? []);

        if ($items === []) {
            $items = [$this->item('HireMe service', (int) $invoice->total)];
        }

        $status = match ($invoice->status) {
            HireInvoice::STATUS_PAID => 'paid',
            HireInvoice::STATUS_VOID => 'void',
            HireInvoice::STATUS_DISPUTED => 'disputed',
            default => 'pending',
        };

        return $this->document(
            service: $this->key(),
            serviceLabel: $this->label(),
            id: (int) $invoice->id,
            number: (string) $invoice->number,
            status: $status,
            title: (string) ($invoice->serviceRequest?->title ?: 'HireMe invoice'),
            description: $invoice->job_type !== null ? (string) $invoice->job_type : null,
            issuedAt: $this->iso($invoice->issued_at ?? $invoice->created_at),
            paidAt: $this->iso($invoice->paid_at),
            subtotal: (int) $invoice->subtotal,
            discount: 0,
            fee: (int) $invoice->platform_fee,
            total: (int) $invoice->total,
            currency: (string) $invoice->currency,
            items: $items,
            user: $user,
            counterparty: ['name' => $counterparty?->name],
            meta: [
                'role' => $isCustomer ? 'customer' : 'professional',
                'due_at' => $this->iso($invoice->due_at),
                'payment_id' => $invoice->payment_id,
                'settlement_plan' => $invoice->settlement_plan,
            ],
        );
    }
}
