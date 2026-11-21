<?php

namespace App\Modules\Invoices\Adapters;

use App\Modules\Invoices\Contracts\InvoiceAdapter;
use App\Modules\Invoices\Support\InvoiceDocument;
use App\Modules\Shared\Support\MarketContext;
use App\Modules\Users\Models\User;
use DateTimeInterface;

abstract class AbstractInvoiceAdapter implements InvoiceAdapter
{
    protected function limit(): int
    {
        return max(1, (int) config('atutu.invoices.adapter_limit', 200));
    }

    protected function currency(?string $code): string
    {
        $code = trim((string) $code);

        return $code !== '' ? $code : app(MarketContext::class)->currencyCode;
    }

    protected function iso(?DateTimeInterface $date): ?string
    {
        return $date?->format(DATE_ATOM);
    }

    protected function money(mixed $value): int
    {
        return (int) round((float) $value);
    }

    /**
     * @return array{name: ?string, email: ?string}
     */
    protected function billedTo(User $user): array
    {
        return [
            'name' => $user->name !== null ? (string) $user->name : null,
            'email' => $user->email !== null ? (string) $user->email : null,
        ];
    }

    /**
     * @param  array{label: string, description?: ?string, quantity?: int, unit_amount?: int, amount: int}  $item
     * @return array{label: string, description: ?string, quantity: int, unit_amount: int, amount: int}
     */
    protected function item(string $label, int $amount, int $quantity = 1, ?int $unitAmount = null, ?string $description = null): array
    {
        return [
            'label' => $label,
            'description' => $description,
            'quantity' => max(1, $quantity),
            'unit_amount' => $unitAmount ?? $amount,
            'amount' => $amount,
        ];
    }

    /**
     * @param  array<int, mixed>  $items
     * @return list<array{label: string, description: ?string, quantity: int, unit_amount: int, amount: int}>
     */
    protected function normalizeJsonItems(array $items): array
    {
        $normalized = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $label = (string) ($item['label'] ?? $item['description'] ?? $item['title'] ?? $item['name'] ?? 'Item');
            $amount = $this->money($item['amount'] ?? $item['total'] ?? $item['line_total'] ?? 0);
            $quantity = (int) ($item['quantity'] ?? $item['qty'] ?? 1);
            $unit = isset($item['unit_amount']) ? $this->money($item['unit_amount']) : null;

            $normalized[] = $this->item($label, $amount, $quantity, $unit);
        }

        if ($normalized === []) {
            $total = 0;

            foreach ($items as $item) {
                if (is_array($item)) {
                    $total += $this->money($item['amount'] ?? $item['total'] ?? 0);
                }
            }

            $normalized[] = $this->item('Invoice total', $total);
        }

        return $normalized;
    }

    protected function document(
        string $service,
        string $serviceLabel,
        int $id,
        string $number,
        string $status,
        string $title,
        ?string $description,
        ?string $issuedAt,
        ?string $paidAt,
        int $subtotal,
        int $discount,
        int $fee,
        int $total,
        string $currency,
        array $items,
        User $user,
        array $counterparty = [],
        array $meta = [],
    ): InvoiceDocument {
        return new InvoiceDocument(
            service: $service,
            serviceLabel: $serviceLabel,
            id: $id,
            number: $number,
            status: $status,
            title: $title,
            description: $description,
            issuedAt: $issuedAt,
            paidAt: $paidAt,
            subtotal: $subtotal,
            discount: $discount,
            fee: $fee,
            total: $total,
            currency: $this->currency($currency),
            items: $items,
            billedTo: $this->billedTo($user),
            counterparty: $counterparty,
            meta: $meta,
        );
    }
}
