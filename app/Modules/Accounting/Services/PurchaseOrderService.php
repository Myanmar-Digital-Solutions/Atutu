<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Models\Document;
use App\Modules\Accounting\Models\DocumentItem;
use App\Modules\Accounting\Models\Party;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Purchase orders: what was asked of a vendor, what arrived, and the bill that
 * follows the arrival.
 *
 * An order is deliberately not a ledger event. Nothing is owed until goods are
 * received and the vendor bills for them, so the order keeps its own statuses
 * outside the ones the ledger and the aged reports read.
 */
class PurchaseOrderService
{
    public function __construct(
        private readonly DocumentService $documents,
        private readonly StockService $stock,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<array<string, mixed>>  $items
     */
    public function create(SuiteWorkspace $workspace, ?SuiteMember $actor, array $attributes, array $items): Document
    {
        $this->assertVendor($workspace, (int) ($attributes['party_id'] ?? 0));

        $order = $this->documents->create($workspace, $actor, [
            ...$attributes,
            'kind' => Document::KIND_ORDER,
        ], $items);

        $expected = $this->dateOrNull($attributes['expected_on'] ?? null);

        if ($expected !== null) {
            $order->forceFill(['expected_on' => $expected])->save();
        }

        return $order->fresh()->load('items.taxRate', 'party');
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<array<string, mixed>>|null  $items
     */
    public function update(SuiteWorkspace $workspace, Document $order, array $attributes, ?array $items = null): Document
    {
        $this->assertOrder($order);

        if ($order->status !== Document::STATUS_DRAFT) {
            throw ValidationException::withMessages(['order' => ['Only a draft order can be changed. Cancel and raise a new one.']]);
        }

        $order = $this->documents->update($workspace, $order, $attributes, $items);

        if (array_key_exists('expected_on', $attributes)) {
            $order->forceFill(['expected_on' => $this->dateOrNull($attributes['expected_on'])])->save();
        }

        return $order->fresh()->load('items.taxRate', 'party');
    }

    /**
     * Send the order to the vendor. This is the moment it stops being a plan.
     */
    public function place(Document $order): Document
    {
        $this->assertOrder($order);

        if ($order->status !== Document::STATUS_DRAFT) {
            throw ValidationException::withMessages(['order' => ['Only a draft order can be placed.']]);
        }

        $order->loadMissing('items');

        if ($order->items->isEmpty()) {
            throw ValidationException::withMessages(['items' => ['Add at least one line before placing the order.']]);
        }

        $order->forceFill(['status' => Document::STATUS_ORDERED])->save();

        return $order->fresh()->load('items', 'party');
    }

    /**
     * Record what arrived. Lines may be received more than once, and never more
     * than was ordered: an over-receipt is a delivery mistake, not an invoice.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    public function receive(SuiteWorkspace $workspace, Document $order, array $lines, ?Carbon $on = null): Document
    {
        $this->assertOrder($order);

        if (! in_array($order->status, [Document::STATUS_ORDERED, Document::STATUS_PARTIALLY_RECEIVED], true)) {
            throw ValidationException::withMessages(['order' => ['This order is already '.$order->status.'.']]);
        }

        $on = ($on ?? now())->copy()->startOfDay();

        $arrived = [];

        BusinessSchema::transaction(function () use ($workspace, $order, $lines, $on, &$arrived): void {
            foreach (array_values($lines) as $index => $line) {
                $item = $order->items->firstWhere('id', (int) ($line['line_id'] ?? 0));

                if ($item === null) {
                    throw ValidationException::withMessages(["lines.{$index}.line_id" => ['That line is not on this order.']]);
                }

                $quantity = round((float) ($line['quantity'] ?? 0), 3);

                if ($quantity <= 0) {
                    throw ValidationException::withMessages(["lines.{$index}.quantity" => ['A received quantity must be greater than zero.']]);
                }

                $received = round((float) $item->received_quantity + $quantity, 3);
                $ordered = round((float) $item->quantity, 3);

                if ($received > $ordered + 0.0005) {
                    throw ValidationException::withMessages([
                        "lines.{$index}.quantity" => ['Only '.$this->show($ordered - (float) $item->received_quantity).' of '.$item->description.' is still outstanding.'],
                    ]);
                }

                $item->forceFill([
                    'received_quantity' => min($received, $ordered),
                    'received_on' => $on,
                ])->save();

                $arrived[] = ['accounting_item_id' => $item->accounting_item_id, 'quantity' => $quantity];
            }

            // The delivery is the stock event, not the invoice for it: goods that
            // arrived are on the shelf whether or not the vendor has billed yet.
            $this->stock->forReceipt($workspace, $order, $arrived, $on);
        });

        $order = $order->fresh()->load('items');

        $order->forceFill(['status' => $this->receiptStatus($order)])->save();

        return $order->fresh()->load('items', 'party');
    }

    /**
     * Turn received quantities into a bill. The merchant pays for what arrived,
     * which is the whole reason a purchase order is worth keeping.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function toBill(SuiteWorkspace $workspace, Document $order, ?SuiteMember $actor, array $attributes = []): Document
    {
        $this->assertOrder($order);

        if (in_array($order->status, [Document::STATUS_BILLED, Document::STATUS_CANCELLED], true)) {
            throw ValidationException::withMessages(['order' => ['This order is already '.$order->status.'.']]);
        }

        if ((float) $order->items->sum('received_quantity') <= 0) {
            throw ValidationException::withMessages(['order' => ['Nothing has been received against this order yet.']]);
        }

        $lines = $order->items
            ->filter(static fn (DocumentItem $item): bool => (float) $item->received_quantity > 0)
            ->map(static fn (DocumentItem $item): array => [
                ...$item->asLine(),
                'quantity' => (float) $item->received_quantity,
            ])
            ->values()
            ->all();

        return BusinessSchema::transaction(function () use ($workspace, $order, $actor, $attributes, $lines): Document {
            $bill = $this->documents->create($workspace, $actor, [
                'kind' => Document::KIND_BILL,
                'party_id' => $order->party_id,
                'issue_date' => $attributes['issue_date'] ?? now()->toDateString(),
                'due_date' => $attributes['due_date'] ?? null,
                'reference' => $order->number,
                'notes' => $attributes['notes'] ?? $order->notes,
                'discount' => 0,
            ], $lines);

            $bill->forceFill(['converted_from_document_id' => $order->id])->save();

            $order->forceFill([
                'status' => Document::STATUS_BILLED,
                'converted_document_id' => $bill->id,
                'converted_at' => now(),
            ])->save();

            if ((bool) ($attributes['issue'] ?? true)) {
                $bill = $this->documents->issue($workspace, $bill->fresh(), $actor?->user_id);
            }

            return $bill->load('items.taxRate', 'party');
        });
    }

    /**
     * Stop an order that will never be delivered. A billed order is already a
     * payable and cannot be un-billed by cancelling.
     */
    public function cancel(Document $order, ?string $reason = null): Document
    {
        $this->assertOrder($order);

        if (in_array($order->status, [Document::STATUS_BILLED, Document::STATUS_CANCELLED], true)) {
            throw ValidationException::withMessages(['order' => ['An order that is '.$order->status.' cannot be cancelled.']]);
        }

        $order->forceFill([
            'status' => Document::STATUS_CANCELLED,
            'notes' => $reason === null || trim($reason) === ''
                ? $order->notes
                : trim((string) $order->notes)."\nCancelled: ".mb_substr(trim($reason), 0, 300),
        ])->save();

        return $order->fresh();
    }

    /**
     * How much of the order has landed, for the screen that shows the bar.
     *
     * @return array{ordered: int, received: int, outstanding: int}
     */
    public function receiptSummary(Document $order): array
    {
        $ordered = 0;
        $received = 0;

        foreach ($order->items as $item) {
            $ordered += (int) $item->line_total;
            $received += (int) floor((float) $item->received_quantity * (int) $item->unit_price);
        }

        return ['ordered' => $ordered, 'received' => $received, 'outstanding' => max(0, $ordered - $received)];
    }

    private function receiptStatus(Document $order): string
    {
        $pending = $order->items->some(
            static fn (DocumentItem $item): bool => (float) $item->received_quantity < (float) $item->quantity - 0.0005,
        );

        return $pending ? Document::STATUS_PARTIALLY_RECEIVED : Document::STATUS_RECEIVED;
    }

    private function assertOrder(Document $order): void
    {
        if (! $order->isPurchaseOrder()) {
            throw ValidationException::withMessages(['order' => ['That document is a '.$order->kind.', not a purchase order.']]);
        }
    }

    private function assertVendor(SuiteWorkspace $workspace, int $partyId): void
    {
        $party = $partyId <= 0 ? null : Party::query()->where('workspace_id', $workspace->id)->whereKey($partyId)->first();

        if ($party === null) {
            throw ValidationException::withMessages(['party_id' => ['Choose the vendor the order goes to.']]);
        }

        if (! $party->trades(Party::KIND_VENDOR)) {
            throw ValidationException::withMessages(['party_id' => [$party->name.' is only a '.$party->kind.'. A purchase order goes to a vendor.']]);
        }
    }

    private function show(float $quantity): string
    {
        return rtrim(rtrim(number_format($quantity, 3, '.', ''), '0'), '.');
    }

    private function dateOrNull(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $value instanceof Carbon
            ? $value->copy()->startOfDay()
            : Carbon::parse((string) $value)->startOfDay();
    }
}
