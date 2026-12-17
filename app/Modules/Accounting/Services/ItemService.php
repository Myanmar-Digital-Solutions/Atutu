<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Document;
use App\Modules\Accounting\Models\Item;
use App\Modules\Accounting\Models\StockMove;
use App\Modules\Accounting\Models\TaxRate;
use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * The catalogue a workspace sells and buys from.
 *
 * An item is created once and read on every line afterwards, so the two answers
 * that used to be typed per invoice — which account this money belongs to, and at
 * what rate it is taxed — are stored against the thing instead.
 */
class ItemService
{
    public function __construct(
        private readonly ChartOfAccounts $chart,
        private readonly StockService $stock,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function save(SuiteWorkspace $workspace, array $attributes, ?Item $item = null, ?SuiteMember $actor = null): Item
    {
        $fields = $this->fields($workspace, $attributes, $item);
        $opening = $item === null ? $this->openingStock($workspace, $attributes, $fields) : null;

        return BusinessSchema::transaction(function () use ($workspace, $item, $fields, $opening, $actor): Item {
            if ($item === null) {
                $created = Item::query()->create($fields + ['workspace_id' => $workspace->id]);

                // The shelf begins where the merchant last counted it. Everything
                // sold or bought before that count stays in the documents, where
                // it already belongs, rather than being re-derived from them.
                if ($opening !== null) {
                    $this->stock->record(
                        $workspace,
                        $created,
                        $opening['quantity'],
                        StockMove::SOURCE_OPENING,
                        $opening['on'],
                        null,
                        'Opening stock',
                        $actor?->user_id,
                    );
                }

                return $created;
            }

            unset($fields['workspace_id'], $fields['item_id']);
            $item->fill($fields);

            if (array_key_exists('is_active', $attributes)) {
                $item->is_active = (bool) $attributes['is_active'];
            }

            $item->save();

            return $item->fresh();
        });
    }

    /**
     * Retire an item. Existing lines keep their own copy of the description and
     * price, so retiring changes nothing already billed — it only stops the item
     * being offered on a new line.
     */
    public function archive(SuiteWorkspace $workspace, Item $item): Item
    {
        $item->forceFill(['is_active' => false])->save();

        return $item->fresh();
    }

    /**
     * What a platform item master entry would become if this workspace adopted it:
     * the master's own words, with the ledger defaults Books has to supply.
     *
     * @return array<string, mixed>
     */
    public function fromMaster(SuiteWorkspace $workspace, int $masterItemId): array
    {
        $master = MarketPriceItem::query()->find($masterItemId);

        if ($master === null) {
            throw ValidationException::withMessages(['item_id' => ['No such item in the platform catalogue.']]);
        }

        $clash = Item::query()
            ->where('workspace_id', $workspace->id)
            ->where('item_id', $master->id)
            ->first();

        if ($clash !== null) {
            throw ValidationException::withMessages([
                'item_id' => ['This workspace already keeps '.$clash->name.' against that catalogue item.'],
            ]);
        }

        $chart = $this->chart->ensure($workspace);

        return [
            'item_id' => (int) $master->id,
            'name' => (string) $master->name,
            'unit' => $master->unit === null ? null : mb_substr((string) $master->unit, 0, 40),
            'description' => $master->description === null ? null : mb_substr((string) $master->description, 0, 1000),
            'kind' => Item::KIND_SALES,
            'income_account_id' => $chart[ChartOfAccounts::REVENUE],
            'purchase_account_id' => $chart[ChartOfAccounts::COGS],
            'sales_price' => 0,
            'purchase_price' => 0,
        ];
    }

    /**
     * The lines a document form may offer. A sales document only shows items that
     * can be sold, so a supplier-only line never appears on a customer invoice.
     *
     * @return list<array<string, mixed>>
     */
    public function options(SuiteWorkspace $workspace, string $direction): array
    {
        $chart = $this->chart->ensure($workspace);
        $items = Item::query()
            ->with(['incomeAccount', 'purchaseAccount', 'taxRate'])
            ->where('workspace_id', $workspace->id)
            ->active()
            ->orderBy('name')
            ->get()
            ->filter(static fn (Item $item): bool => $direction === Document::DIRECTION_OUT
                ? $item->buysFrom()
                : $item->sellsTo())
            ->values();

        // A document form that can see the shelf warns before the merchant
        // promises goods that are not there; it never refuses the line, because
        // a back order is a normal Tuesday and Books is not the storeroom door.
        $onHand = $this->stock->onHand($workspace, $items->pluck('id')->map(static fn ($id): int => (int) $id)->all());

        return $items
            ->map(static fn (Item $item): array => [
                'id' => (int) $item->id,
                'code' => $item->code,
                'name' => $item->name,
                'kind' => $item->kind,
                'unit' => $item->unit,
                'price' => $item->priceFor($direction),
                'track_stock' => (bool) $item->track_stock,
                'on_hand' => $item->track_stock ? ($onHand[(int) $item->id] ?? 0.0) : null,
                'account_id' => $item->accountIdFor($direction)
                    ?? ($direction === Document::DIRECTION_OUT
                        ? $chart[ChartOfAccounts::COGS]
                        : null),
                'account' => $direction === Document::DIRECTION_OUT
                    ? $item->purchaseAccount?->name
                    : $item->incomeAccount?->name,
                'tax_rate_id' => $item->tax_rate_id === null ? null : (int) $item->tax_rate_id,
                'tax_label' => $item->taxRate?->name,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function fields(SuiteWorkspace $workspace, array $attributes, ?Item $item): array
    {
        $chart = $this->chart->ensure($workspace);
        $name = trim((string) ($attributes['name'] ?? ''));

        if ($name === '') {
            throw ValidationException::withMessages(['name' => ['An item needs a name.']]);
        }

        $kind = (string) ($attributes['kind'] ?? $item?->kind ?? Item::KIND_SALES);

        if (! in_array($kind, Item::KINDS, true)) {
            throw ValidationException::withMessages(['kind' => ['Choose sales, purchase or both.']]);
        }

        return [
            'workspace_id' => $workspace->id,
            'item_id' => $this->masterId($workspace, $attributes['item_id'] ?? null, $item),
            'code' => $this->code($workspace, $attributes['code'] ?? null, $item),
            'name' => mb_substr($name, 0, 160),
            'kind' => $kind,
            'unit' => $this->text($attributes['unit'] ?? null, 40),
            'income_account_id' => $this->account(
                $workspace,
                $attributes['income_account_id'] ?? null,
                $chart[ChartOfAccounts::REVENUE],
                'income',
            ),
            'purchase_account_id' => $this->account(
                $workspace,
                $attributes['purchase_account_id'] ?? null,
                $chart[ChartOfAccounts::COGS],
                'expense',
            ),
            'tax_rate_id' => $this->taxRate($workspace, $attributes['tax_rate_id'] ?? null),
            'sales_price' => max(0, (int) ($attributes['sales_price'] ?? 0)),
            'purchase_price' => max(0, (int) ($attributes['purchase_price'] ?? 0)),
            'track_stock' => (bool) ($attributes['track_stock'] ?? $item?->track_stock ?? false),
            'reorder_point' => $this->quantity($attributes['reorder_point'] ?? $item?->reorder_point ?? 0),
            'description' => $this->text($attributes['description'] ?? null, 1000),
            'is_active' => (bool) ($attributes['is_active'] ?? true),
        ];
    }

    /**
     * How many were on the shelf the day the item was written down.
     *
     * A count is only meaningful for a thing whose shelf is being kept, so an
     * opening quantity against an untracked item is refused rather than dropped:
     * silently losing it is how a merchant comes to distrust the figure.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $fields
     * @return array{quantity: float, on: Carbon}|null
     */
    private function openingStock(SuiteWorkspace $workspace, array $attributes, array $fields): ?array
    {
        $quantity = $this->quantity($attributes['opening_quantity'] ?? 0, 'opening_quantity');

        if ($quantity === 0.0) {
            return null;
        }

        if (! $fields['track_stock']) {
            throw ValidationException::withMessages([
                'opening_quantity' => ['Opening stock is only kept for an item whose stock is tracked.'],
            ]);
        }

        return [
            'quantity' => $quantity,
            'on' => Carbon::parse((string) ($attributes['opening_on'] ?? now()))->startOfDay(),
        ];
    }

    /**
     * A stock figure to three places: the same grain a document line is counted
     * in, so a shelf and an invoice can be compared without a rounding argument.
     */
    private function quantity(mixed $value, string $field = 'reorder_point'): float
    {
        $quantity = round(abs((float) $value), 3);

        if ($quantity > 1000000000) {
            throw ValidationException::withMessages([$field => ['That is not a quantity a shelf can hold.']]);
        }

        return $quantity;
    }

    private function masterId(SuiteWorkspace $workspace, mixed $value, ?Item $item): ?int
    {
        if ($value === null || $value === '') {
            return $item === null ? null : $item->item_id;
        }

        $id = (int) $value;

        if ($id > 0 && MarketPriceItem::query()->whereKey($id)->doesntExist()) {
            throw ValidationException::withMessages(['item_id' => ['No such item in the platform catalogue.']]);
        }

        return $id > 0 ? $id : null;
    }

    private function code(SuiteWorkspace $workspace, mixed $value, ?Item $item): ?string
    {
        $code = strtoupper(trim((string) $value));

        if ($code === '') {
            return null;
        }

        $clash = Item::query()
            ->where('workspace_id', $workspace->id)
            ->where('code', mb_substr($code, 0, 32))
            ->when($item !== null, fn ($q) => $q->whereKeyNot($item->id))
            ->exists();

        if ($clash) {
            throw ValidationException::withMessages(['code' => ['Another item already uses that SKU.']]);
        }

        return mb_substr($code, 0, 32);
    }

    /**
     * An item's account must be of the side it earns or spends on, otherwise the
     * catalogue quietly posts revenue into an expense account and the trial
     * balance still balances while the profit and loss reads wrong.
     */
    private function account(SuiteWorkspace $workspace, mixed $value, int $default, string $want): int
    {
        $id = (int) ($value ?? 0);

        if ($id <= 0) {
            return $default;
        }

        $account = Account::query()
            ->where('workspace_id', $workspace->id)
            ->whereKey($id)
            ->first();

        if ($account === null) {
            throw ValidationException::withMessages(['account_id' => ['No such account in this workspace.']]);
        }

        if ($account->type !== $want) {
            throw ValidationException::withMessages([
                'account_id' => [$account->name.' is a '.$account->type.' account; an item needs a '.$want.' one.'],
            ]);
        }

        return (int) $account->id;
    }

    private function taxRate(SuiteWorkspace $workspace, mixed $value): ?int
    {
        $id = (int) ($value ?? 0);

        if ($id <= 0) {
            return null;
        }

        $rate = TaxRate::query()->where('workspace_id', $workspace->id)->whereKey($id)->first();

        if ($rate === null) {
            throw ValidationException::withMessages(['tax_rate_id' => ['No such tax rate in this workspace.']]);
        }

        return (int) $rate->id;
    }

    private function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
