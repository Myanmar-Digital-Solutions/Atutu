<?php

namespace App\Modules\Trade\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeTender;
use App\Modules\Trade\Models\TradeTenderBid;
use App\Modules\Trade\Models\TradeTenderLot;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Supplier bids stay sealed: amounts are only serialised to the owning bidder
 * or to the agency committee after the tender has been opened.
 */
class BidService
{
    public function __construct(
        private readonly TradeAccessService $access,
        private readonly TradeAuditService $audit,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(User $actor, TradeOrganization $supplier, TradeTender $tender, array $attributes): TradeTenderBid
    {
        $this->assertBidder($actor, $supplier);
        $this->assertAcceptsBids($tender);

        if ($tender->bids()->where('supplier_org_id', $supplier->id)->exists()) {
            throw ValidationException::withMessages([
                'bid' => ['Your organization already has a bid for this tender. Edit it instead.'],
            ]);
        }

        $items = $this->normalizeItems($tender, $attributes['items'] ?? []);
        $total = array_sum(array_column($items, 'line_total'));

        return DB::transaction(function () use ($actor, $supplier, $tender, $attributes, $items, $total): TradeTenderBid {
            $bid = $tender->bids()->create([
                'supplier_org_id' => $supplier->id,
                'submitted_by' => $actor->id,
                'status' => TradeTenderBid::STATUS_DRAFT,
                'currency' => $tender->currency,
                'currency_exponent' => (int) $tender->currency_exponent,
                'total_amount' => $total,
                'lead_time_days' => isset($attributes['lead_time_days']) ? max(0, (int) $attributes['lead_time_days']) : null,
                'validity_days' => isset($attributes['validity_days']) ? max(0, (int) $attributes['validity_days']) : null,
                'bid_bond_status' => $tender->requires_bid_bond
                    ? TradeTenderBid::BOND_REQUIRED
                    : TradeTenderBid::BOND_NONE,
                'notes' => $attributes['notes'] ?? null,
            ]);

            $bid->items()->createMany($items);

            $this->audit->record($bid, 'tender.bid_created', $actor, (int) $supplier->id, null, $bid->status, null, [
                'tender_id' => $tender->id,
                'total' => $total,
            ]);

            return $bid->refresh()->load(['items.lot', 'tender', 'supplierOrg']);
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(User $actor, TradeTenderBid $bid, array $attributes): TradeTenderBid
    {
        $bid->loadMissing('tender');
        $this->assertOwner($actor, $bid);

        if ($bid->status !== TradeTenderBid::STATUS_DRAFT) {
            throw ValidationException::withMessages([
                'bid' => ['Only a draft bid can be edited.'],
            ]);
        }

        $this->assertAcceptsBids($bid->tender);

        $bid->fill([
            'lead_time_days' => isset($attributes['lead_time_days'])
                ? max(0, (int) $attributes['lead_time_days'])
                : $bid->lead_time_days,
            'validity_days' => isset($attributes['validity_days'])
                ? max(0, (int) $attributes['validity_days'])
                : $bid->validity_days,
            'notes' => $attributes['notes'] ?? $bid->notes,
        ])->save();

        if (array_key_exists('items', $attributes)) {
            $items = $this->normalizeItems($bid->tender, $attributes['items']);

            DB::transaction(function () use ($bid, $items): void {
                $bid->items()->delete();
                $bid->items()->createMany($items);
                $bid->forceFill([
                    'total_amount' => array_sum(array_column($items, 'line_total')),
                ])->save();
            });
        }

        $this->audit->record($bid, 'tender.bid_updated', $actor, (int) $bid->supplier_org_id, null, $bid->status, null, [
            'total' => (int) $bid->total_amount,
        ]);

        return $bid->refresh()->load(['items.lot', 'tender', 'supplierOrg']);
    }

    public function submit(User $actor, TradeTenderBid $bid): TradeTenderBid
    {
        $bid->loadMissing(['tender', 'items']);
        $this->assertOwner($actor, $bid);

        if ($bid->status !== TradeTenderBid::STATUS_DRAFT) {
            throw ValidationException::withMessages([
                'bid' => ['This bid has already been submitted.'],
            ]);
        }

        $this->assertAcceptsBids($bid->tender);

        $expectedLots = $bid->tender->lots()->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $pricedLots = $bid->items->pluck('lot_id')->map(fn ($id) => (int) $id)->sort()->values()->all();

        if ($expectedLots !== $pricedLots) {
            throw ValidationException::withMessages([
                'items' => ['Price every lot on the tender before submitting the bid.'],
            ]);
        }

        if ($bid->tender->requires_bid_bond && $bid->bid_bond_status !== TradeTenderBid::BOND_VERIFIED) {
            throw ValidationException::withMessages([
                'bid_bond' => ['The bid bond must be verified by the agency before submission.'],
            ]);
        }

        $from = $bid->status;

        $bid->forceFill([
            'status' => TradeTenderBid::STATUS_SUBMITTED,
            'submitted_at' => now(),
        ])->save();

        $this->audit->record($bid, 'tender.bid_submitted', $actor, (int) $bid->supplier_org_id, $from, $bid->status, null, [
            'tender_id' => $bid->tender_id,
            'total' => (int) $bid->total_amount,
        ]);

        $this->notifications->notifyMany(
            $this->access->activeUserIds((int) $bid->tender->agency_org_id),
            'trade.bid_received',
            'Tender bid received',
            $bid->supplierOrg()->value('name').' submitted a sealed bid for '.$bid->tender->title.'.',
            ['trade_tender_id' => $bid->tender_id, 'trade_tender_bid_id' => $bid->id],
        );

        return $bid->refresh()->load(['items.lot', 'tender', 'supplierOrg']);
    }

    public function withdraw(User $actor, TradeTenderBid $bid, ?string $reason = null): TradeTenderBid
    {
        $bid->loadMissing('tender');
        $this->assertOwner($actor, $bid);

        if (! in_array($bid->status, [TradeTenderBid::STATUS_DRAFT, TradeTenderBid::STATUS_SUBMITTED], true)) {
            throw ValidationException::withMessages([
                'bid' => ['This bid can no longer be withdrawn.'],
            ]);
        }

        if ($bid->tender->opened_at !== null) {
            throw ValidationException::withMessages([
                'bid' => ['Bids cannot be withdrawn after the tender is opened.'],
            ]);
        }

        if ($bid->tender->submission_deadline_at !== null && $bid->tender->submission_deadline_at->isPast()) {
            throw ValidationException::withMessages([
                'bid' => ['Bids cannot be withdrawn after the submission deadline.'],
            ]);
        }

        $from = $bid->status;

        $bid->forceFill([
            'status' => TradeTenderBid::STATUS_WITHDRAWN,
            'withdrawn_at' => now(),
            'withdraw_reason' => $reason,
        ])->save();

        $this->audit->record($bid, 'tender.bid_withdrawn', $actor, (int) $bid->supplier_org_id, $from, $bid->status, $reason);

        return $bid->refresh();
    }

    public function recordBond(User $actor, TradeTenderBid $bid): TradeTenderBid
    {
        $bid->loadMissing('tender');
        $tender = $bid->tender;

        abort_if(
            ! $this->access->canManageTender($actor, $this->agency($tender))
            && ! $this->access->isAdmin($actor),
            403,
            'Only the procuring agency can verify a bid bond.',
        );

        if (! $tender->requires_bid_bond) {
            throw ValidationException::withMessages([
                'bid_bond' => ['This tender does not require a bid bond.'],
            ]);
        }

        if (! in_array($bid->status, [TradeTenderBid::STATUS_DRAFT, TradeTenderBid::STATUS_SUBMITTED], true)) {
            throw ValidationException::withMessages([
                'bid' => ['The bid bond can no longer be updated for this bid.'],
            ]);
        }

        $from = $bid->bid_bond_status;
        $bid->forceFill(['bid_bond_status' => TradeTenderBid::BOND_VERIFIED])->save();

        $this->audit->record($bid, 'tender.bid_bond_verified', $actor, (int) $tender->agency_org_id, $from, $bid->bid_bond_status, null, [
            'tender_id' => $tender->id,
        ]);

        $this->notifications->notifyMany(
            $this->access->activeUserIds((int) $bid->supplier_org_id),
            'trade.bid_bond_verified',
            'Bid bond verified',
            'Your bid bond for '.$tender->title.' has been verified.',
            ['trade_tender_id' => $tender->id, 'trade_tender_bid_id' => $bid->id],
        );

        return $bid->refresh();
    }

    /**
     * @param  list<array<string, mixed>>|null  $rawItems
     * @return list<array<string, mixed>>
     */
    private function normalizeItems(TradeTender $tender, mixed $rawItems): array
    {
        $lots = $tender->lots()->get()->keyBy('id');

        if ($lots->isEmpty()) {
            throw ValidationException::withMessages([
                'items' => ['The tender has no lots to bid on.'],
            ]);
        }

        if (! is_array($rawItems) || $rawItems === []) {
            throw ValidationException::withMessages([
                'items' => ['Price every lot on the tender.'],
            ]);
        }

        $normalized = [];
        $seen = [];

        foreach (array_values($rawItems) as $index => $item) {
            $lotId = (int) ($item['lot_id'] ?? 0);
            /** @var TradeTenderLot|null $lot */
            $lot = $lots->get($lotId);

            if ($lot === null) {
                throw ValidationException::withMessages([
                    "items.$index.lot_id" => ['That lot does not belong to this tender.'],
                ]);
            }

            if (isset($seen[$lotId])) {
                throw ValidationException::withMessages([
                    "items.$index.lot_id" => ['Each lot can only be priced once.'],
                ]);
            }

            $seen[$lotId] = true;

            $quantity = (int) ($item['quantity'] ?? $lot->quantity);
            $unitPrice = (int) ($item['unit_price'] ?? 0);

            if ($quantity < 1 || $quantity > (int) $lot->quantity) {
                throw ValidationException::withMessages([
                    "items.$index.quantity" => ['Quantity must be between 1 and the lot quantity.'],
                ]);
            }

            if ($unitPrice < 1) {
                throw ValidationException::withMessages([
                    "items.$index.unit_price" => ['Enter a positive unit price.'],
                ]);
            }

            $normalized[] = [
                'lot_id' => $lotId,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'line_total' => $quantity * $unitPrice,
                'lead_time_days' => isset($item['lead_time_days']) ? max(0, (int) $item['lead_time_days']) : null,
                'specs' => $item['specs'] ?? null,
            ];
        }

        if (count($normalized) !== $lots->count()) {
            throw ValidationException::withMessages([
                'items' => ['Price every lot on the tender.'],
            ]);
        }

        return $normalized;
    }

    private function agency(TradeTender $tender): TradeOrganization
    {
        $agency = TradeOrganization::query()->find($tender->agency_org_id);

        abort_if($agency === null, 422, 'The procuring agency is no longer available.');

        return $agency;
    }

    private function assertBidder(User $actor, TradeOrganization $supplier): void
    {
        if (! $this->access->canSell($actor, $supplier)) {
            abort(403, 'Only the bidding organization sales team can manage bids.');
        }

        if (! $supplier->canTrade()) {
            throw ValidationException::withMessages([
                'organization' => ['Verify your organization before bidding on tenders.'],
            ]);
        }
    }

    private function assertOwner(User $actor, TradeTenderBid $bid): void
    {
        $supplier = TradeOrganization::query()->find($bid->supplier_org_id);

        if ($supplier === null || ! $this->access->canSell($actor, $supplier)) {
            abort(403, 'Only the bidding organization can manage this bid.');
        }
    }

    private function assertAcceptsBids(TradeTender $tender): void
    {
        if (! $tender->isAcceptingBids()) {
            throw ValidationException::withMessages([
                'tender' => ['This tender is not accepting bids.'],
            ]);
        }
    }
}
