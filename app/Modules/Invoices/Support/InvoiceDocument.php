<?php

namespace App\Modules\Invoices\Support;

use App\Modules\Wallet\Support\Money;

class InvoiceDocument
{
    public const STATUS_LABELS = [
        'paid' => 'Paid',
        'pending' => 'Pending',
        'processing' => 'Processing',
        'partially_paid' => 'Partially paid',
        'refunded' => 'Refunded',
        'cancelled' => 'Cancelled',
        'failed' => 'Failed',
        'expired' => 'Expired',
        'void' => 'Void',
        'disputed' => 'Disputed',
    ];

    /**
     * @param  list<array{label: string, description?: ?string, quantity?: int, unit_amount?: int, amount: int}>  $items
     * @param  array{name?: ?string, email?: ?string}  $billedTo
     * @param  array{name?: ?string}  $counterparty
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public readonly string $service,
        public readonly string $serviceLabel,
        public readonly int $id,
        public readonly string $number,
        public readonly string $status,
        public readonly string $title,
        public readonly ?string $description,
        public readonly ?string $issuedAt,
        public readonly ?string $paidAt,
        public readonly int $subtotal,
        public readonly int $discount,
        public readonly int $fee,
        public readonly int $total,
        public readonly string $currency,
        public readonly array $items,
        public readonly array $billedTo,
        public readonly array $counterparty = [],
        public readonly array $meta = [],
    ) {}

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? ucfirst(str_replace('_', ' ', $this->status));
    }

    public function formattedTotal(): string
    {
        return $this->formatMoney($this->total);
    }

    public function formatMoney(int $amount): string
    {
        return Money::format($amount, $this->currency);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'service' => $this->service,
            'service_label' => $this->serviceLabel,
            'id' => $this->id,
            'number' => $this->number,
            'status' => $this->status,
            'status_label' => $this->statusLabel(),
            'title' => $this->title,
            'description' => $this->description,
            'issued_at' => $this->issuedAt,
            'paid_at' => $this->paidAt,
            'subtotal' => $this->subtotal,
            'discount' => $this->discount,
            'fee' => $this->fee,
            'total' => $this->total,
            'currency' => $this->currency,
            'formatted' => [
                'subtotal' => $this->formatMoney($this->subtotal),
                'discount' => $this->formatMoney($this->discount),
                'fee' => $this->formatMoney($this->fee),
                'total' => $this->formatMoney($this->total),
            ],
            'items' => $this->items,
            'billed_to' => $this->billedTo,
            'counterparty' => $this->counterparty === [] ? null : $this->counterparty,
            'meta' => $this->meta === [] ? null : $this->meta,
        ];
    }
}
