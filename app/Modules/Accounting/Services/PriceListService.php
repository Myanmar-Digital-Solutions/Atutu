<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Models\Item;
use App\Modules\Accounting\Models\Party;
use App\Modules\Accounting\Models\PriceList;
use App\Modules\Accounting\Models\PriceListItem;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

class PriceListService
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function save(SuiteWorkspace $workspace, array $attributes, ?PriceList $priceList = null): PriceList
    {
        $partyId = $this->partyId($workspace, $attributes['party_id'] ?? null, array_key_exists('party_id', $attributes) || $priceList === null
            ? null
            : $priceList?->party_id);
        $startsAt = $this->date($attributes['starts_at'] ?? ($priceList?->starts_at?->toDateString()));
        $endsAt = $this->date($attributes['ends_at'] ?? ($priceList?->ends_at?->toDateString()));

        if ($startsAt !== null && $endsAt !== null && $startsAt->gt($endsAt)) {
            throw ValidationException::withMessages(['ends_at' => ['The end date must be on or after the start date.']]);
        }

        $items = array_key_exists('items', $attributes)
            ? $this->items($workspace, $attributes['items'])
            : null;

        return BusinessSchema::transaction(function () use ($workspace, $attributes, $priceList, $partyId, $startsAt, $endsAt, $items): PriceList {
            $row = $priceList ?? new PriceList;
            $row->fill([
                'workspace_id' => $workspace->id,
                'name' => trim((string) ($attributes['name'] ?? $priceList?->name ?? '')),
                'currency' => $workspace->currencyCode(),
                'party_id' => $partyId,
                'starts_at' => $startsAt?->toDateString(),
                'ends_at' => $endsAt?->toDateString(),
                'status' => (string) ($attributes['status'] ?? $priceList?->status ?? PriceList::STATUS_ACTIVE),
            ]);

            if ($row->name === '') {
                throw ValidationException::withMessages(['name' => ['A price list needs a name.']]);
            }

            if (! in_array($row->status, [PriceList::STATUS_ACTIVE, PriceList::STATUS_ARCHIVED], true)) {
                throw ValidationException::withMessages(['status' => ['Choose active or archived.']]);
            }

            $row->save();

            if ($items !== null) {
                $row->items()->delete();
                foreach ($items as $item) {
                    $row->items()->create($item);
                }
            }

            return $row->fresh(['party', 'items.item']);
        });
    }

    public function archive(PriceList $priceList): PriceList
    {
        $priceList->forceFill(['status' => PriceList::STATUS_ARCHIVED])->save();

        return $priceList->fresh(['party', 'items.item']);
    }

    /**
     * Apply a selected customer price list. The catalogue fills the remaining
     * description and account fields.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    public function apply(SuiteWorkspace $workspace, mixed $priceListId, ?int $partyId, mixed $on, array $items, string $direction): array
    {
        if ($priceListId === null || $priceListId === '' || $direction !== 'in') {
            return $items;
        }

        $priceList = PriceList::query()
            ->with('items')
            ->where('workspace_id', $workspace->id)
            ->whereKey((int) $priceListId)
            ->active()
            ->first();

        if ($priceList === null) {
            throw ValidationException::withMessages(['price_list_id' => ['Choose an active price list in this workspace.']]);
        }

        $date = CarbonImmutable::parse((string) $on);
        if (! $priceList->coversDate($date) || ($priceList->party_id !== null && $priceList->party_id !== $partyId)) {
            throw ValidationException::withMessages(['price_list_id' => ['That price list is not valid for this customer or date.']]);
        }

        $tiers = $priceList->items->groupBy('item_id');

        return array_map(static function (array $item) use ($tiers): array {
            $itemId = (int) ($item['accounting_item_id'] ?? 0);
            $quantity = (float) ($item['quantity'] ?? 1);
            $tier = $tiers->get($itemId, collect())
                ->filter(static fn (PriceListItem $line): bool => (int) $line->min_quantity <= $quantity)
                ->sortByDesc('min_quantity')
                ->first();

            return $tier === null ? $item : [...$item, 'unit_price' => (int) $tier->unit_amount];
        }, $items);
    }

    /**
     * Return active lists ordered so a contact-specific list wins over the default.
     * The desk can then show the merchant exactly which prices will be used.
     *
     * @return list<array<string, mixed>>
     */
    public function options(SuiteWorkspace $workspace, ?int $partyId, ?string $on = null): array
    {
        $date = $on === null ? CarbonImmutable::today() : CarbonImmutable::parse($on);
        $rows = PriceList::query()
            ->with(['party', 'items.item'])
            ->where('workspace_id', $workspace->id)
            ->active()
            ->where(static function ($query) use ($partyId): void {
                $query->whereNull('party_id');

                if ($partyId !== null) {
                    $query->orWhere('party_id', $partyId);
                }
            })
            ->orderByRaw('party_id IS NULL')
            ->orderBy('name')
            ->get()
            ->filter(static fn (PriceList $row): bool => $row->coversDate($date));

        return $rows->map(fn (PriceList $row): array => $this->payload($row, $partyId))->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(PriceList $priceList, ?int $partyId = null): array
    {
        $items = $priceList->relationLoaded('items') ? $priceList->items : $priceList->items()->with('item')->get();
        $party = $priceList->relationLoaded('party') ? $priceList->party : $priceList->party;

        return [
            'id' => (int) $priceList->id,
            'name' => $priceList->name,
            'currency' => $priceList->currency,
            'party_id' => $priceList->party_id === null ? null : (int) $priceList->party_id,
            'party' => $party === null ? null : [
                'id' => (int) $party->id,
                'name' => $party->name,
                'kind' => $party->kind,
            ],
            'starts_at' => $priceList->starts_at?->toDateString(),
            'ends_at' => $priceList->ends_at?->toDateString(),
            'status' => $priceList->status,
            'items' => $items->map(static fn (PriceListItem $line): array => [
                'id' => (int) $line->id,
                'item_id' => (int) $line->item_id,
                'item' => $line->item === null ? null : [
                    'id' => (int) $line->item->id,
                    'code' => $line->item->code,
                    'name' => $line->item->name,
                    'unit' => $line->item->unit,
                ],
                'unit_amount' => (int) $line->unit_amount,
                'min_quantity' => (int) $line->min_quantity,
            ])->all(),
            'is_party_specific' => $priceList->party_id !== null,
            'matches_party' => $priceList->party_id === null || $priceList->party_id === $partyId,
        ];
    }

    private function partyId(SuiteWorkspace $workspace, mixed $value, ?int $fallback): ?int
    {
        if ($value === null || $value === '') {
            return $fallback;
        }

        $party = Party::query()
            ->where('workspace_id', $workspace->id)
            ->whereKey((int) $value)
            ->customers()
            ->first();

        if ($party === null) {
            throw ValidationException::withMessages(['party_id' => ['Choose a customer in this workspace.']]);
        }

        return (int) $party->id;
    }

    /**
     * @return list<array{item_id:int,unit_amount:int,min_quantity:int}>
     */
    private function items(SuiteWorkspace $workspace, mixed $value): array
    {
        if (! is_array($value)) {
            throw ValidationException::withMessages(['items' => ['Price list items must be an array.']]);
        }

        $seen = [];
        $result = [];

        foreach ($value as $index => $line) {
            if (! is_array($line)) {
                throw ValidationException::withMessages(["items.$index" => ['Each price list item must be an object.']]);
            }

            $itemId = (int) ($line['item_id'] ?? 0);
            $minQuantity = (int) ($line['min_quantity'] ?? 1);
            $key = $itemId.':'.$minQuantity;

            if ($itemId <= 0 || $minQuantity < 1 || isset($seen[$key])) {
                throw ValidationException::withMessages(["items.$index" => ['Choose a unique item and quantity tier.']]);
            }

            $item = Item::query()
                ->where('workspace_id', $workspace->id)
                ->active()
                ->whereKey($itemId)
                ->first();

            if ($item === null || ! $item->sellsTo()) {
                throw ValidationException::withMessages(["items.$index.item_id" => ['Choose an active sales item in this workspace.']]);
            }

            $seen[$key] = true;
            $result[] = [
                'item_id' => $itemId,
                'unit_amount' => max(0, (int) ($line['unit_amount'] ?? 0)),
                'min_quantity' => $minQuantity,
            ];
        }

        return $result;
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        return $value === null || $value === '' ? null : CarbonImmutable::parse((string) $value)->startOfDay();
    }
}
