<?php

namespace App\Modules\Trade\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Trade\Models\TradeContract;
use App\Modules\Trade\Models\TradeEscrowHold;
use App\Modules\Trade\Models\TradeG2gAgreement;
use App\Modules\Trade\Models\TradeOrder;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeQuote;
use App\Modules\Trade\Models\TradeRfq;
use App\Modules\Trade\Models\TradeTender;
use App\Modules\Trade\Models\TradeTenderBid;
use App\Modules\Users\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Turns an awarded quotation into a trade order, then drives the order state
 * machine. Money never moves here: funding, release and refunds are delegated
 * to EscrowService so every balance change still posts a wallet ledger entry.
 */
class OrderService
{
    public function __construct(
        private readonly TradeAccessService $access,
        private readonly TradeAuditService $audit,
        private readonly EscrowService $escrow,
        private readonly ContractService $contracts,
        private readonly NotificationService $notifications,
        private readonly RiskService $risk,
    ) {}

    /**
     * Snapshot the awarded quotation into an order. Runs inside the caller's
     * transaction so an award never produces a half-created order.
     */
    public function createFromQuote(User $actor, TradeQuote $quote, TradeRfq $rfq): TradeOrder
    {
        $quote->loadMissing(['items', 'supplierOrg']);

        if ($quote->order()->exists()) {
            throw ValidationException::withMessages([
                'quote' => ['This quotation already has an order.'],
            ]);
        }

        $buyerOrg = $rfq->buyer_org_id === null
            ? null
            : TradeOrganization::query()->find($rfq->buyer_org_id);
        $sellerOrg = $quote->supplierOrg;

        if ($sellerOrg === null) {
            throw ValidationException::withMessages([
                'seller' => ['The selling organization is no longer available.'],
            ]);
        }

        $total = (int) $quote->total_amount;
        $mode = $buyerOrg === null ? TradeOrder::MODE_B2C : TradeOrder::MODE_B2B;
        $commissionBps = $this->commissionBps($sellerOrg, $mode);
        $requiresApproval = $this->requiresApproval($buyerOrg, $total);

        $order = TradeOrder::query()->create([
            'number' => $this->nextNumber(),
            'mode' => $mode,
            'buyer_org_id' => $buyerOrg?->id,
            'seller_org_id' => $sellerOrg->id,
            'buyer_user_id' => (int) $rfq->buyer_user_id,
            'seller_user_id' => (int) $quote->created_by,
            'source_type' => TradeOrder::SOURCE_QUOTE,
            'source_id' => $quote->id,
            'quote_id' => $quote->id,
            'currency' => $quote->currency,
            'currency_exponent' => (int) $quote->currency_exponent,
            'fx_rate' => 1,
            'settlement_currency' => $quote->currency,
            'settlement_amount' => $total,
            'subtotal' => (int) $quote->subtotal,
            'shipping_fee' => (int) $quote->shipping_cost,
            'insurance_fee' => 0,
            'inspection_fee' => 0,
            'discount_total' => 0,
            'total' => $total,
            'deposit_amount' => 0,
            'balance_amount' => $total,
            'commission_bps' => $commissionBps,
            'commission_amount' => intdiv($total * $commissionBps, 10000),
            'incoterm' => $quote->incoterm,
            'payment_terms' => $quote->payment_terms,
            'destination_country' => $rfq->destination_country,
            'destination_city' => $rfq->destination_city,
            'status' => $requiresApproval
                ? TradeOrder::STATUS_PENDING_APPROVAL
                : TradeOrder::STATUS_PENDING_PAYMENT,
            'payment_status' => TradeOrder::PAYMENT_UNPAID,
            'escrow_status' => TradeOrder::ESCROW_NONE,
            'requires_approval' => $requiresApproval,
            'placed_at' => now(),
            'notes' => $quote->notes,
        ]);

        foreach ($quote->items as $item) {
            $order->items()->create([
                'quote_item_id' => $item->id,
                'line_no' => $item->line_no,
                'name' => $item->name,
                'description' => $item->description,
                'specs' => $item->specs,
                'quantity' => $item->quantity,
                'unit' => $item->unit,
                'unit_price' => $item->unit_price,
                'line_total' => $item->line_total,
            ]);
        }

        $this->escrow->holdFor($order);

        $contract = $this->contracts->draftForOrder($actor, $order);

        if ($contract !== null) {
            $order->forceFill(['contract_id' => $contract->id])->save();
        }

        $this->audit->record($order, 'order.created', $actor, $buyerOrg?->id, null, $order->status, null, [
            'quote_id' => $quote->id,
            'rfq_id' => $rfq->id,
            'total' => $total,
            'commission_bps' => $commissionBps,
        ]);

        $this->notifications->notifyMany(
            $this->auditRecipients($order),
            'trade.order_created',
            'Trade order created',
            'Order '.$order->number.' was created for '.$sellerOrg->name.'.',
            ['trade_order_id' => $order->id, 'trade_quote_id' => $quote->id],
        );

        $this->risk->evaluateOrder($actor, $order);

        return $order->refresh()->load(['items', 'escrowHold', 'contract']);
    }

    public function approve(User $actor, TradeOrder $order): TradeOrder
    {
        if (! $this->canApprove($actor, $order)) {
            abort(403, 'Only the buying organization can approve this order.');
        }

        return DB::transaction(function () use ($actor, $order): TradeOrder {
            $order = TradeOrder::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if ($order->status !== TradeOrder::STATUS_PENDING_APPROVAL) {
                throw ValidationException::withMessages([
                    'order' => ['This order is not waiting for approval.'],
                ]);
            }

            if ($order->isGovernment()
                && (int) $order->buyer_user_id === (int) $actor->id
                && ! $this->access->isAdmin($actor)) {
                throw ValidationException::withMessages([
                    'approver' => ['The officer who raised the purchase order cannot approve it.'],
                ]);
            }

            $from = $order->status;
            $attributes = [
                'approved_at' => now(),
                'approved_by' => $actor->id,
            ];
            $awaitingCounterparty = false;

            if ($order->mode === TradeOrder::MODE_G2B) {
                $attributes['status'] = TradeOrder::STATUS_PROCESSING;
                $attributes['processing_at'] = now();
            } elseif ($order->mode === TradeOrder::MODE_G2G && $order->counterparty_approved_at !== null) {
                $attributes['status'] = TradeOrder::STATUS_PROCESSING;
                $attributes['processing_at'] = now();
            } else {
                $awaitingCounterparty = true;
            }

            $order->forceFill($attributes)->save();

            $this->audit->record($order, 'order.approved', $actor, $this->buyerOrgId($order), $from, $order->status);

            $recipients = $this->sellerUserIds($order);

            $this->notifications->notifyMany(
                $recipients,
                'trade.order_approved',
                'Order approved',
                $awaitingCounterparty
                    ? 'Order '.$order->number.' was approved by the buyer agency and awaits seller agency approval.'
                    : 'Order '.$order->number.' was approved and is ready for processing.',
                ['trade_order_id' => $order->id],
            );

            return $order->refresh();
        });
    }

    public function approveCounterparty(User $actor, TradeOrder $order): TradeOrder
    {
        if ($order->mode !== TradeOrder::MODE_G2G) {
            throw ValidationException::withMessages([
                'order' => ['Only a G2G order needs seller agency approval.'],
            ]);
        }

        $allowed = $this->access->isAdmin($actor)
            || ($order->seller_org_id !== null && $this->access->canApprove($actor, $order->sellerOrg));

        abort_if(! $allowed, 403, 'Only the selling agency approver can approve this order.');

        return DB::transaction(function () use ($actor, $order): TradeOrder {
            $order = TradeOrder::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if ($order->status !== TradeOrder::STATUS_PENDING_APPROVAL) {
                throw ValidationException::withMessages([
                    'order' => ['This order is no longer waiting for approval.'],
                ]);
            }

            if ($order->counterparty_approved_at !== null) {
                throw ValidationException::withMessages([
                    'order' => ['The selling agency already approved this order.'],
                ]);
            }

            $from = $order->status;

            $order->forceFill([
                'counterparty_approved_at' => now(),
                'counterparty_approved_by' => $actor->id,
                'status' => $order->approved_at !== null
                    ? TradeOrder::STATUS_PROCESSING
                    : TradeOrder::STATUS_PENDING_APPROVAL,
                'processing_at' => $order->approved_at !== null ? now() : $order->processing_at,
            ])->save();

            $this->audit->record($order, 'order.counterparty_approved', $actor, $order->seller_org_id === null ? null : (int) $order->seller_org_id, $from, $order->status);

            $this->notifications->notifyMany(
                $this->auditRecipients($order),
                'trade.order_approved',
                'Order approved',
                'Order '.$order->number.' was approved by the selling agency.',
                ['trade_order_id' => $order->id],
            );

            return $order->refresh();
        });
    }

    public function recordTreasuryPayment(User $actor, TradeOrder $order, string $reference): TradeOrder
    {
        if (! $order->isGovernment()) {
            throw ValidationException::withMessages([
                'order' => ['Treasury payments only apply to government orders.'],
            ]);
        }

        abort_if(! $this->access->canRecordTreasury($actor, $order), 403, 'Only the buying agency finance team can record treasury payment.');

        $reference = trim($reference);

        if ($reference === '') {
            throw ValidationException::withMessages([
                'treasury_reference' => ['Record the treasury payment reference.'],
            ]);
        }

        return DB::transaction(function () use ($actor, $order, $reference): TradeOrder {
            $order = TradeOrder::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if (in_array($order->status, [TradeOrder::STATUS_CANCELLED, TradeOrder::STATUS_REFUNDED], true)) {
                throw ValidationException::withMessages([
                    'order' => ['A cancelled order cannot be paid.'],
                ]);
            }

            if ($order->isTreasuryPaid()) {
                throw ValidationException::withMessages([
                    'order' => ['This order has already been paid by treasury.'],
                ]);
            }

            if (in_array($order->status, [TradeOrder::STATUS_PENDING_APPROVAL, TradeOrder::STATUS_PENDING_PAYMENT], true)) {
                throw ValidationException::withMessages([
                    'order' => ['Approve the order before recording a treasury payment.'],
                ]);
            }

            $order->forceFill([
                'payment_status' => TradeOrder::PAYMENT_EXTERNAL,
                'treasury_reference' => $reference,
                'treasury_paid_at' => now(),
            ])->save();

            $this->audit->record($order, 'order.treasury_paid', $actor, $this->buyerOrgId($order), null, $order->status, null, [
                'treasury_reference' => $reference,
            ]);

            $this->notifications->notifyMany(
                $this->sellerUserIds($order),
                'trade.order_paid',
                'Treasury payment recorded',
                'Payment for order '.$order->number.' was recorded by the agency treasury.',
                ['trade_order_id' => $order->id],
            );

            return $order->refresh();
        });
    }

    public function recordGrn(User $actor, TradeOrder $order, ?string $note = null): TradeOrder
    {
        if (! $order->isGovernment()) {
            throw ValidationException::withMessages([
                'order' => ['Goods received notes only apply to government orders.'],
            ]);
        }

        abort_if(! $this->access->canRecordGrn($actor, $order), 403, 'Only the buying agency receiving team can record a GRN.');

        return DB::transaction(function () use ($actor, $order, $note): TradeOrder {
            $order = TradeOrder::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if ($order->status !== TradeOrder::STATUS_DELIVERED) {
                throw ValidationException::withMessages([
                    'order' => ['Record the GRN after the order has been delivered.'],
                ]);
            }

            if ($order->grn_recorded_at !== null) {
                throw ValidationException::withMessages([
                    'order' => ['A goods received note is already recorded for this order.'],
                ]);
            }

            $order->forceFill(['grn_recorded_at' => now()])->save();

            $this->audit->record($order, 'order.grn_recorded', $actor, $this->buyerOrgId($order), null, $order->status, $note);

            return $order->refresh();
        });
    }

    /**
     * Government orders have no escrow: completion is buyer acceptance after
     * the GRN, with treasury payment recorded separately.
     */
    public function completeGovernment(User $actor, TradeOrder $order): TradeOrder
    {
        if (! $order->isGovernment()) {
            throw ValidationException::withMessages([
                'order' => ['This order uses escrow acceptance instead.'],
            ]);
        }

        $this->assertBuyer($actor, $order);

        return DB::transaction(function () use ($actor, $order): TradeOrder {
            $order = TradeOrder::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if (! in_array($order->status, [TradeOrder::STATUS_DELIVERED, TradeOrder::STATUS_ACCEPTED], true)) {
                throw ValidationException::withMessages([
                    'order' => ['Only a delivered order can be completed.'],
                ]);
            }

            if (! $order->hasGrn()) {
                throw ValidationException::withMessages([
                    'order' => ['Record the goods received note before completing the order.'],
                ]);
            }

            $from = $order->status;

            $order->forceFill([
                'status' => TradeOrder::STATUS_COMPLETED,
                'accepted_at' => $order->accepted_at ?? now(),
                'completed_at' => now(),
            ])->save();

            $this->audit->record($order, 'order.completed', $actor, $this->buyerOrgId($order), $from, $order->status);

            $this->escrow->awardCompletionPoints($order);

            $this->notifications->notifyMany(
                $this->sellerUserIds($order),
                'trade.order_completed',
                'Order completed',
                'Order '.$order->number.' was completed by the buying agency.',
                ['trade_order_id' => $order->id],
            );

            return $order->refresh();
        });
    }

    public function createFromTender(User $actor, TradeTender $tender, TradeTenderBid $bid, ?TradeContract $contract = null): TradeOrder
    {
        $bid->loadMissing(['items.lot', 'supplierOrg']);

        if (TradeOrder::query()->where('tender_bid_id', $bid->id)->exists()) {
            throw ValidationException::withMessages([
                'bid' => ['This bid already has a purchase order.'],
            ]);
        }

        $agency = TradeOrganization::query()->find($tender->agency_org_id);
        $sellerOrg = $bid->supplierOrg;

        if ($agency === null || $sellerOrg === null) {
            throw ValidationException::withMessages([
                'organization' => ['The contracting organizations are no longer available.'],
            ]);
        }

        $total = (int) $bid->total_amount;

        $order = TradeOrder::query()->create([
            'number' => $this->nextNumber(),
            'mode' => TradeOrder::MODE_G2B,
            'buyer_org_id' => $agency->id,
            'seller_org_id' => $sellerOrg->id,
            'buyer_user_id' => (int) $tender->created_by,
            'seller_user_id' => (int) $bid->submitted_by,
            'source_type' => TradeOrder::SOURCE_TENDER,
            'source_id' => $tender->id,
            'tender_id' => $tender->id,
            'tender_bid_id' => $bid->id,
            'contract_id' => $contract?->id,
            'currency' => $bid->currency,
            'currency_exponent' => (int) $bid->currency_exponent,
            'fx_rate' => 1,
            'settlement_currency' => $bid->currency,
            'settlement_amount' => $total,
            'subtotal' => $total,
            'shipping_fee' => 0,
            'insurance_fee' => 0,
            'inspection_fee' => 0,
            'discount_total' => 0,
            'total' => $total,
            'deposit_amount' => 0,
            'balance_amount' => $total,
            'commission_bps' => 0,
            'commission_amount' => 0,
            'payment_terms' => 'government_treasury',
            'destination_country' => $agency->country_code,
            'destination_city' => $agency->city,
            'destination_address' => $agency->address,
            'status' => TradeOrder::STATUS_PENDING_APPROVAL,
            'payment_status' => TradeOrder::PAYMENT_UNPAID,
            'escrow_status' => TradeOrder::ESCROW_NONE,
            'requires_approval' => true,
            'placed_at' => now(),
            'notes' => 'Awarded tender '.$tender->number,
        ]);

        foreach ($bid->items as $item) {
            $order->items()->create([
                'line_no' => (int) $item->lot->lot_no,
                'name' => $item->lot->title,
                'description' => $item->lot->description,
                'specs' => $item->specs ?? $item->lot->specs,
                'quantity' => (int) $item->quantity,
                'unit' => $item->lot->unit,
                'unit_price' => (int) $item->unit_price,
                'line_total' => (int) $item->line_total,
            ]);
        }

        $this->audit->record($order, 'order.created', $actor, (int) $agency->id, null, $order->status, null, [
            'tender_id' => $tender->id,
            'tender_bid_id' => $bid->id,
            'total' => $total,
        ]);

        $this->notifications->notifyMany(
            $this->auditRecipients($order),
            'trade.order_created',
            'Purchase order created',
            'Purchase order '.$order->number.' was created from tender '.$tender->number.'.',
            ['trade_order_id' => $order->id, 'trade_tender_id' => $tender->id],
        );

        $this->risk->evaluateOrder($actor, $order);

        return $order->refresh()->load(['items', 'contract']);
    }

    public function createFromAgreement(User $actor, TradeG2gAgreement $agreement, array $attributes): TradeOrder
    {
        $buyer = TradeOrganization::query()->find($agreement->buyer_agency_org_id);
        $seller = TradeOrganization::query()->find($agreement->seller_agency_org_id);

        if ($buyer === null || $seller === null) {
            throw ValidationException::withMessages([
                'organization' => ['The contracting agencies are no longer available.'],
            ]);
        }

        $items = $this->normalizeAgreementItems($attributes['items'] ?? []);
        $total = array_sum(array_column($items, 'line_total'));

        $sellerUserIds = $this->access->activeUserIds((int) $seller->id);

        $order = TradeOrder::query()->create([
            'number' => $this->nextNumber(),
            'mode' => TradeOrder::MODE_G2G,
            'buyer_org_id' => $buyer->id,
            'seller_org_id' => $seller->id,
            'buyer_user_id' => $actor->id,
            'seller_user_id' => $sellerUserIds->first() ?? (int) $agreement->created_by,
            'source_type' => TradeOrder::SOURCE_G2G,
            'source_id' => $agreement->id,
            'g2g_agreement_id' => $agreement->id,
            'contract_id' => $agreement->contract_id,
            'currency' => $agreement->currency,
            'currency_exponent' => (int) $agreement->currency_exponent,
            'fx_rate' => 1,
            'settlement_currency' => $agreement->currency,
            'settlement_amount' => $total,
            'subtotal' => $total,
            'shipping_fee' => 0,
            'insurance_fee' => 0,
            'inspection_fee' => 0,
            'discount_total' => 0,
            'total' => $total,
            'deposit_amount' => 0,
            'balance_amount' => $total,
            'commission_bps' => 0,
            'commission_amount' => 0,
            'payment_terms' => 'government_treasury',
            'destination_country' => $attributes['destination_country'] ?? $buyer->country_code,
            'destination_city' => $attributes['destination_city'] ?? $buyer->city,
            'destination_address' => $attributes['destination_address'] ?? $buyer->address,
            'status' => TradeOrder::STATUS_PENDING_APPROVAL,
            'payment_status' => TradeOrder::PAYMENT_UNPAID,
            'escrow_status' => TradeOrder::ESCROW_NONE,
            'requires_approval' => true,
            'placed_at' => now(),
            'notes' => $attributes['notes'] ?? ('Draw-down against agreement '.$agreement->number),
        ]);

        $order->items()->createMany($items);

        $this->audit->record($order, 'order.created', $actor, (int) $buyer->id, null, $order->status, null, [
            'g2g_agreement_id' => $agreement->id,
            'total' => $total,
        ]);

        $this->notifications->notifyMany(
            $this->auditRecipients($order),
            'trade.order_created',
            'G2G draw-down order created',
            'Order '.$order->number.' was created against agreement '.$agreement->number.'.',
            ['trade_order_id' => $order->id, 'trade_g2g_agreement_id' => $agreement->id],
        );

        $this->risk->evaluateOrder($actor, $order);

        return $order->refresh()->load(['items', 'contract']);
    }

    /**
     * @param  list<array<string, mixed>>|null  $rawItems
     * @return list<array<string, mixed>>
     */
    private function normalizeAgreementItems(mixed $rawItems): array
    {
        if (! is_array($rawItems) || $rawItems === []) {
            throw ValidationException::withMessages([
                'items' => ['Add at least one item to the draw-down order.'],
            ]);
        }

        $max = max(1, (int) config('atutu.trades.g2g.max_drawdown_items', 100));

        if (count($rawItems) > $max) {
            throw ValidationException::withMessages([
                'items' => ['A draw-down order can contain at most '.$max.' items.'],
            ]);
        }

        $normalized = [];

        foreach (array_values($rawItems) as $index => $item) {
            $name = trim((string) ($item['name'] ?? ''));
            $quantity = (int) ($item['quantity'] ?? 0);
            $unitPrice = (int) ($item['unit_price'] ?? 0);

            if ($name === '' || $quantity < 1 || $unitPrice < 1) {
                throw ValidationException::withMessages([
                    "items.$index" => ['Each item needs a name, quantity and positive unit price.'],
                ]);
            }

            $normalized[] = [
                'line_no' => $index + 1,
                'name' => $name,
                'description' => $item['description'] ?? null,
                'specs' => $item['specs'] ?? null,
                'quantity' => $quantity,
                'unit' => $item['unit'] ?? null,
                'unit_price' => $unitPrice,
                'line_total' => $quantity * $unitPrice,
            ];
        }

        return $normalized;
    }

    public function cancel(User $actor, TradeOrder $order, ?string $reason = null): TradeOrder
    {
        $isBuyer = $this->isBuyerMember($actor, $order);
        $isSeller = $this->isSellerMember($actor, $order);
        $isAdmin = $this->access->isAdmin($actor);

        abort_if(! $isBuyer && ! $isSeller && ! $isAdmin, 403, 'Only the buyer or seller can cancel this order.');

        if ($order->escrow_status === TradeOrder::ESCROW_FUNDED
            || $order->escrow_status === TradeOrder::ESCROW_PARTIALLY_RELEASED) {
            abort_if(! $isBuyer && ! $isAdmin, 403, 'A funded order can only be cancelled by the buyer.');
        }

        return DB::transaction(function () use ($actor, $order, $reason): TradeOrder {
            $order = TradeOrder::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if (! $order->canBeCancelled()) {
                throw ValidationException::withMessages([
                    'order' => ['This order can no longer be cancelled.'],
                ]);
            }

            $from = $order->status;
            $hold = TradeEscrowHold::query()->where('order_id', $order->id)->first();

            if ($hold !== null && $hold->status === TradeEscrowHold::STATUS_PENDING) {
                $this->escrow->closePending($order);
            } elseif ($hold !== null && $hold->isOpen()) {
                $this->escrow->refund($actor, $order, null, false, $reason ?? 'Order cancelled');
                $order = $order->refresh();
            }

            $order->forceFill([
                'status' => TradeOrder::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancelled_by' => $actor->id,
                'cancel_reason' => $reason,
            ])->save();

            $this->audit->record($order, 'order.cancelled', $actor, $this->buyerOrgId($order), $from, $order->status, $reason);

            $this->notifications->notifyMany(
                $this->auditRecipients($order),
                'trade.order_cancelled',
                'Order cancelled',
                'Order '.$order->number.' was cancelled.',
                ['trade_order_id' => $order->id],
            );

            return $order->refresh();
        });
    }

    public function markProcessing(User $actor, TradeOrder $order): TradeOrder
    {
        $this->assertSeller($actor, $order);

        return $this->transition($actor, $order, [TradeOrder::STATUS_FUNDED], [
            'status' => TradeOrder::STATUS_PROCESSING,
            'processing_at' => now(),
        ], 'order.processing', 'Order processing', 'Order '.$order->number.' is now being processed.');
    }

    public function markReadyToShip(User $actor, TradeOrder $order): TradeOrder
    {
        $this->assertSeller($actor, $order);

        return $this->transition($actor, $order, [TradeOrder::STATUS_PROCESSING], [
            'status' => TradeOrder::STATUS_READY_TO_SHIP,
        ], 'order.ready_to_ship', 'Order ready to ship', 'Order '.$order->number.' is ready to ship.');
    }

    public function confirmDelivery(User $actor, TradeOrder $order): TradeOrder
    {
        $this->assertBuyer($actor, $order);

        return $this->transition($actor, $order, [TradeOrder::STATUS_SHIPPED], [
            'status' => TradeOrder::STATUS_DELIVERED,
            'delivered_at' => now(),
        ], 'order.delivered', 'Order delivered', 'Order '.$order->number.' was delivered.');
    }

    /**
     * Buyer acceptance releases the full remaining escrow to the seller. The
     * release call also completes the order once the hold is fully settled.
     */
    public function accept(User $actor, TradeOrder $order): TradeOrder
    {
        $this->assertBuyer($actor, $order);

        if ($order->isGovernment()) {
            return $this->completeGovernment($actor, $order);
        }

        if (! in_array($order->status, [TradeOrder::STATUS_DELIVERED, TradeOrder::STATUS_SHIPPED], true)) {
            throw ValidationException::withMessages([
                'order' => ['Only a delivered order can be accepted.'],
            ]);
        }

        if (! $order->isEscrowActive()) {
            throw ValidationException::withMessages([
                'escrow' => ['This order has no funded escrow to release.'],
            ]);
        }

        return DB::transaction(function () use ($actor, $order): TradeOrder {
            $order = TradeOrder::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            $from = $order->status;

            $order->forceFill([
                'status' => TradeOrder::STATUS_ACCEPTED,
                'accepted_at' => now(),
            ])->save();

            $this->audit->record($order, 'order.accepted', $actor, $this->buyerOrgId($order), $from, $order->status);

            $this->escrow->release($actor, $order);

            return $order->refresh();
        });
    }

    private function transition(
        User $actor,
        TradeOrder $order,
        array $fromStatuses,
        array $attributes,
        string $action,
        string $title,
        string $body,
    ): TradeOrder {
        return DB::transaction(function () use ($actor, $order, $fromStatuses, $attributes, $action, $title, $body): TradeOrder {
            $order = TradeOrder::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if (! in_array($order->status, $fromStatuses, true)) {
                throw ValidationException::withMessages([
                    'order' => ['This action is not allowed in the current order state.'],
                ]);
            }

            $from = $order->status;
            $order->forceFill($attributes)->save();

            $this->audit->record($order, $action, $actor, $this->buyerOrgId($order), $from, $order->status);

            $this->notifications->notifyMany(
                $this->auditRecipients($order),
                'trade.'.str_replace('order.', 'order_', $action),
                $title,
                $body,
                ['trade_order_id' => $order->id],
            );

            return $order->refresh();
        });
    }

    private function commissionBps(TradeOrganization $seller, string $mode): int
    {
        $override = $seller->commission_bps_override;

        $bps = $override !== null
            ? (int) $override
            : (int) config(
                $mode === TradeOrder::MODE_B2C ? 'atutu.trades.b2c_commission_bps' : 'atutu.trades.commission_bps',
                $mode === TradeOrder::MODE_B2C ? 500 : 300,
            );

        return max(0, min(10000, $bps));
    }

    private function requiresApproval(?TradeOrganization $buyerOrg, int $total): bool
    {
        if ($buyerOrg?->require_order_approval) {
            return true;
        }

        $threshold = (int) config('atutu.trades.orders.approval_threshold', 0);

        return $threshold > 0 && $total >= $threshold;
    }

    private function canApprove(User $actor, TradeOrder $order): bool
    {
        if ($this->access->isAdmin($actor)) {
            return true;
        }

        if ((int) $order->buyer_user_id === (int) $actor->id) {
            return true;
        }

        return $order->buyer_org_id !== null
            && $this->access->canApprove($actor, $order->buyerOrg);
    }

    private function assertBuyer(User $actor, TradeOrder $order): void
    {
        abort_if(! $this->isBuyerMember($actor, $order), 403, 'Only the buyer can perform this action.');
    }

    private function assertSeller(User $actor, TradeOrder $order): void
    {
        abort_if(! $this->isSellerMember($actor, $order) && ! $this->access->isAdmin($actor), 403, 'Only the seller can perform this action.');
    }

    private function isBuyerMember(User $actor, TradeOrder $order): bool
    {
        return (int) $order->buyer_user_id === (int) $actor->id
            || ($order->buyer_org_id !== null && $this->access->canBuy($actor, $order->buyerOrg));
    }

    private function isSellerMember(User $actor, TradeOrder $order): bool
    {
        return (int) $order->seller_user_id === (int) $actor->id
            || ($order->seller_org_id !== null && $this->access->canSell($actor, $order->sellerOrg));
    }

    private function buyerOrgId(TradeOrder $order): ?int
    {
        return $order->buyer_org_id === null ? null : (int) $order->buyer_org_id;
    }

    /**
     * @return Collection<int, int>
     */
    private function sellerUserIds(TradeOrder $order): Collection
    {
        $ids = collect($order->seller_user_id === null ? [] : [(int) $order->seller_user_id]);

        if ($order->seller_org_id !== null) {
            $ids = $ids->merge($this->access->activeUserIds((int) $order->seller_org_id));
        }

        return $ids->map(fn ($id) => (int) $id)->filter(fn (int $id) => $id > 0)->unique()->values();
    }

    /**
     * @return Collection<int, int>
     */
    private function auditRecipients(TradeOrder $order): Collection
    {
        $ids = $this->sellerUserIds($order)->merge([(int) $order->buyer_user_id]);

        if ($order->buyer_org_id !== null) {
            $ids = $ids->merge($this->access->activeUserIds((int) $order->buyer_org_id));
        }

        return $ids->map(fn ($id) => (int) $id)->filter(fn (int $id) => $id > 0)->unique()->values();
    }

    private function nextNumber(): string
    {
        do {
            $number = 'TRO-'.now()->format('ymd').'-'.strtoupper(Str::random(6));
        } while (TradeOrder::query()->where('number', $number)->exists());

        return $number;
    }
}
