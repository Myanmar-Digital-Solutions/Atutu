<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Models\Document;
use App\Modules\Accounting\Models\DocumentItem;
use App\Modules\Accounting\Models\Item;
use App\Modules\Accounting\Models\StockMove;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * The shelf: how many of a thing the workspace currently has.
 *
 * Zoho Books counts stock from the papers rather than from a number someone
 * maintains by hand, and this does the same. Goods leave on an invoice, come
 * back on a credit note, arrive on a bill or on the receipt of a purchase
 * order, and go back to the vendor on a debit note. A draft moves nothing,
 * because nothing has happened yet; voiding an issued document is answered with
 * its own opposite movement rather than by deleting history, so the on-hand
 * figure is always the sum of the rows beside it.
 *
 * What deliberately does not happen here: no journal is posted. These are
 * quantities, and the money a shelf is worth is read from the accounts that
 * were already written when the goods were bought. Turning on tracking for an
 * item therefore does not rewrite the past — the merchant counts what is
 * actually on the shelf and enters it as opening stock, which is how a stock
 * taking is supposed to work.
 */
class StockService
{
    /**
     * One movement, written only for an item whose shelf is being counted.
     */
    public function record(
        SuiteWorkspace $workspace,
        Item $item,
        float $quantity,
        string $source,
        Carbon $on,
        ?Document $document = null,
        ?string $reason = null,
        ?int $userId = null,
    ): ?StockMove {
        $quantity = round($quantity, 3);
        $note = $reason === null ? '' : mb_substr(trim($reason), 0, 255);

        if (! $item->track_stock || $quantity === 0.0) {
            return null;
        }

        return StockMove::query()->create([
            'workspace_id' => $workspace->id,
            'accounting_item_id' => $item->id,
            'document_id' => $document?->id,
            'quantity' => $quantity,
            'source' => $source,
            'occurred_on' => $on->copy()->startOfDay(),
            'reason' => $note === '' ? null : $note,
            'created_by' => $userId,
        ]);
    }

    /**
     * Count the goods a document trades, the moment it becomes real.
     */
    public function forDocument(SuiteWorkspace $workspace, Document $document, ?int $userId = null): void
    {
        $movement = $this->movementFor($document);

        if ($movement === null) {
            return;
        }

        [$sign, $source] = $movement;
        $on = $document->issue_date ?? now();

        BusinessSchema::transaction(function () use ($workspace, $document, $sign, $source, $on, $userId): void {
            foreach ($this->trackedLines($document) as [$item, $quantity]) {
                $this->record($workspace, $item, $sign * $quantity, $source, $on, $document, null, $userId);
            }
        });
    }

    /**
     * Undo a document's movements because the document has been withdrawn.
     *
     * The reversing rows are written today and name the document they cancel: a
     * shelf count that quietly dropped the voided rows would disagree with the
     * papers a merchant can still pull out of the drawer.
     */
    public function reverseDocument(SuiteWorkspace $workspace, Document $document, ?int $userId = null): void
    {
        $moves = StockMove::query()
            ->where('workspace_id', $workspace->id)
            ->where('document_id', $document->id)
            ->get();

        if ($moves->isEmpty()) {
            return;
        }

        BusinessSchema::transaction(function () use ($workspace, $document, $moves, $userId): void {
            foreach ($moves as $move) {
                $item = Item::query()
                    ->where('workspace_id', $workspace->id)
                    ->find($move->accounting_item_id);

                if ($item === null) {
                    continue;
                }

                $this->record(
                    $workspace,
                    $item,
                    -((float) $move->quantity),
                    $move->source,
                    now(),
                    $document,
                    'Voided '.$document->number,
                    $userId,
                );
            }
        });
    }

    /**
     * Count what arrived against a purchase order.
     *
     * A receipt is the moment the goods are in the building, which is why the
     * bill that is later raised from the same order must not count them again.
     *
     * @param  list<array<string, mixed>>  $lines  the quantities that arrived, as recorded on the order
     */
    public function forReceipt(SuiteWorkspace $workspace, Document $order, array $lines, Carbon $on, ?int $userId = null): void
    {
        BusinessSchema::transaction(function () use ($workspace, $order, $lines, $on, $userId): void {
            foreach ($lines as $line) {
                $item = $this->trackedItem($workspace, (int) ($line['accounting_item_id'] ?? 0));
                $quantity = round((float) ($line['quantity'] ?? 0), 3);

                if ($item === null || $quantity <= 0) {
                    continue;
                }

                $this->record($workspace, $item, $quantity, StockMove::SOURCE_RECEIPT, $on, null, 'Received against '.$order->number, $userId);
            }
        });
    }

    /**
     * The merchant's own correction: a count, a breakage, a thing found behind a
     * shelf. It is the only movement that is not caused by a document, so it is
     * the only one that has to say why it happened.
     */
    public function adjust(
        SuiteWorkspace $workspace,
        Item $item,
        float $quantity,
        string $reason,
        Carbon $on,
        ?int $userId = null,
    ): StockMove {
        $quantity = round($quantity, 3);

        if ($quantity === 0.0) {
            throw ValidationException::withMessages(['quantity' => ['Say how much to add or take off, and which way.']]);
        }

        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => ['A stock correction has to say why.']]);
        }

        if (! $item->track_stock) {
            throw ValidationException::withMessages(['item' => [$item->name.' does not keep a stock count. Turn stock tracking on for it first.']]);
        }

        $move = $this->record(
            $workspace,
            $item,
            $quantity,
            StockMove::SOURCE_ADJUST,
            $on,
            null,
            $reason,
            $userId,
        );

        if ($move === null) {
            throw ValidationException::withMessages(['item' => ['That item does not keep a stock count.']]);
        }

        return $move;
    }

    /**
     * The shelf as a sum, for as many items as one read wants, optionally as it
     * stood at the end of a past day.
     *
     * @param  list<int>  $itemIds
     * @return array<int, float>
     */
    public function onHand(SuiteWorkspace $workspace, array $itemIds = [], ?Carbon $through = null): array
    {
        $totals = StockMove::query()
            ->where('workspace_id', $workspace->id)
            ->when($itemIds !== [], fn ($q) => $q->whereIn('accounting_item_id', $itemIds))
            ->upTo($through)
            ->selectRaw('accounting_item_id, coalesce(sum(quantity), 0) as total')
            ->groupBy('accounting_item_id')
            ->pluck('total', 'accounting_item_id');

        $onHand = [];

        // An item nobody has moved yet is not missing from the shelf: it is
        // empty, and a screen that shows a gap reads as a broken figure.
        foreach ($itemIds as $id) {
            $onHand[(int) $id] = round((float) ($totals->get($id) ?? 0), 3);
        }

        if ($itemIds === []) {
            foreach ($totals as $id => $total) {
                $onHand[(int) $id] = round((float) $total, 3);
            }
        }

        return $onHand;
    }

    /**
     * What is on the shelves, what it is worth at the cost the catalogue records,
     * and which items are asking to be bought again.
     *
     * The value is a reading of the purchase price the merchant set against the
     * item, not a ledger balance: no journal is written from a shelf count, and
     * the trial balance is unchanged by anything on this screen.
     *
     * @return array{rows: list<array<string, mixed>>, totals: array<string, int|float>}
     */
    public function summary(SuiteWorkspace $workspace, string $state = 'all', ?string $search = null): array
    {
        $items = Item::query()
            ->with(['incomeAccount', 'purchaseAccount', 'taxRate'])
            ->where('workspace_id', $workspace->id)
            ->where('track_stock', true)
            ->when($search !== null && trim($search) !== '', function ($q) use ($search): void {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], trim($search)).'%';

                $q->where(static fn ($inner) => $inner
                    ->where('name', 'like', $like)
                    ->orWhere('code', 'like', $like));
            })
            ->orderBy('name')
            ->get();

        $onHand = $this->onHand($workspace, $items->pluck('id')->map(static fn ($id): int => (int) $id)->all());

        $rows = $items->map(static function (Item $item) use ($onHand): array {
            $quantity = $onHand[(int) $item->id] ?? 0.0;

            return [
                'item' => $item,
                'quantity_on_hand' => $quantity,
                'reorder_point' => round((float) $item->reorder_point, 3),
                'stock_value' => (int) floor($quantity * (int) $item->purchase_price),
                'state' => self::state($item, $quantity),
            ];
        })->all();

        $shown = array_values(array_filter(
            $rows,
            static fn (array $row): bool => $state === 'all' || $row['state'] === $state,
        ));

        return [
            'rows' => $shown,
            'totals' => [
                'tracked_items' => count($rows),
                'shown_items' => count($shown),
                'stock_value' => array_sum(array_column($shown, 'stock_value')),
                'low_stock' => count(array_filter($shown, static fn (array $r): bool => $r['state'] === 'low')),
                'out_of_stock' => count(array_filter($shown, static fn (array $r): bool => $r['state'] === 'out')),
            ],
        ];
    }

    /**
     * The story behind one shelf figure, newest first.
     */
    public function movements(SuiteWorkspace $workspace, Item $item, int $limit = 50)
    {
        return StockMove::query()
            ->with('document')
            ->where('workspace_id', $workspace->id)
            ->where('accounting_item_id', $item->id)
            ->latest('occurred_on')
            ->latest('id')
            ->limit($limit)
            ->get();
    }

    /**
     * Whether the shelf is a problem, said once so a list and a report cannot
     * describe the same number two ways. An empty shelf is `out`; a shelf under
     * the level the merchant chose is `low`; anything else is `ok`.
     */
    public static function state(Item $item, float $quantity): string
    {
        $reorder = round((float) $item->reorder_point, 3);

        return $quantity <= 0
            ? 'out'
            : ($reorder > 0 && $quantity < $reorder ? 'low' : 'ok');
    }

    /**
     * Which way the goods travel for this kind of paper, and what the movement
     * is called. Null for anything that does not trade goods: an estimate is a
     * quote, a purchase order is a request, a retainer is money for work not
     * done, and an expense is a taxi ride.
     *
     * @return array{0: int, 1: string}|null
     */
    private function movementFor(Document $document): ?array
    {
        if (in_array($document->kind, [
            Document::KIND_ESTIMATE,
            Document::KIND_ORDER,
            Document::KIND_RETAINER,
            Document::KIND_EXPENSE,
        ], true)) {
            return null;
        }

        // The goods were counted when they arrived against the order; a bill for
        // them is the paperwork, not a second delivery.
        if ($document->kind === Document::KIND_BILL
            && $document->convertedFrom?->isPurchaseOrder()) {
            return null;
        }

        $sign = $document->isSalesSide() ? -1 : 1;
        $source = $document->isReversal() ? StockMove::SOURCE_RETURN : ($document->isSalesSide() ? StockMove::SOURCE_SALE : StockMove::SOURCE_PURCHASE);

        return [$document->isReversal() ? -$sign : $sign, $source];
    }

    /**
     * @return list<array{0: Item, 1: float}>
     */
    private function trackedLines(Document $document): array
    {
        $lines = $document->items->filter(static fn (DocumentItem $line): bool => $line->accounting_item_id !== null);
        $catalogue = Item::query()
            ->where('workspace_id', $document->workspace_id)
            ->whereIn('id', $lines->pluck('accounting_item_id')->unique()->all())
            ->where('track_stock', true)
            ->get()
            ->keyBy('id');

        $tracked = [];

        foreach ($lines as $line) {
            $item = $catalogue->get((int) $line->accounting_item_id);

            if ($item !== null) {
                $tracked[] = [$item, round((float) $line->quantity, 3)];
            }
        }

        return $tracked;
    }

    private function trackedItem(SuiteWorkspace $workspace, int $itemId): ?Item
    {
        if ($itemId <= 0) {
            return null;
        }

        return Item::query()
            ->where('workspace_id', $workspace->id)
            ->whereKey($itemId)
            ->where('track_stock', true)
            ->first();
    }
}
