<?php

namespace App\Modules\Trade\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Trade\Models\TradeNegotiation;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeQuote;
use App\Modules\Trade\Models\TradeRfq;
use App\Modules\Trade\Models\TradeRfqInvite;
use App\Modules\Users\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class QuoteService
{
    public function __construct(
        private readonly TradeAccessService $access,
        private readonly TradeAuditService $audit,
        private readonly RfqService $rfqs,
        private readonly TradeConversationService $conversations,
        private readonly OrderService $orders,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(
        User $actor,
        TradeOrganization $supplier,
        TradeRfq $rfq,
        array $attributes,
    ): TradeQuote {
        if (! $this->access->canSell($actor, $supplier)) {
            abort(403, 'Your organization role cannot submit quotations.');
        }

        if (! $supplier->canTrade()) {
            throw ValidationException::withMessages([
                'organization' => ['Verify your organization before submitting quotations.'],
            ]);
        }

        if (! $rfq->isAcceptingQuotes()) {
            throw ValidationException::withMessages([
                'rfq' => ['This RFQ is no longer accepting quotations.'],
            ]);
        }

        if ($rfq->visibility === TradeRfq::VISIBILITY_INVITED
            && ! $this->rfqs->hasOpenInvite($rfq, (int) $supplier->id)
            && ! $this->supplierHasInvite($rfq, (int) $supplier->id)) {
            throw ValidationException::withMessages([
                'rfq' => ['This RFQ is invite-only. Ask the buyer for an invitation.'],
            ]);
        }

        $active = $rfq->quotes()
            ->where('supplier_org_id', $supplier->id)
            ->whereIn('status', [TradeQuote::STATUS_DRAFT, TradeQuote::STATUS_SENT, TradeQuote::STATUS_REVISED])
            ->exists();

        if ($active) {
            throw ValidationException::withMessages([
                'quote' => ['You already have an active quotation for this RFQ. Revise it instead.'],
            ]);
        }

        $items = $this->normalizeItems($rfq, $attributes['items'] ?? []);
        $shipping = max(0, (int) ($attributes['shipping_cost'] ?? 0));
        $subtotal = array_sum(array_column($items, 'line_total'));
        $validUntil = $this->validUntil($attributes['valid_until'] ?? null);

        return DB::transaction(function () use ($actor, $supplier, $rfq, $attributes, $items, $shipping, $subtotal, $validUntil): TradeQuote {
            $conversation = $this->conversations->forRfq($rfq);

            $quote = $rfq->quotes()->create([
                'supplier_org_id' => $supplier->id,
                'created_by' => $actor->id,
                'currency' => $rfq->currency,
                'currency_exponent' => (int) $rfq->currency_exponent,
                'incoterm' => $attributes['incoterm'] ?? $rfq->incoterm,
                'subtotal' => $subtotal,
                'shipping_cost' => $shipping,
                'total_amount' => $subtotal + $shipping,
                'lead_time_days' => isset($attributes['lead_time_days']) ? max(0, (int) $attributes['lead_time_days']) : null,
                'valid_until' => $validUntil,
                'payment_terms' => $attributes['payment_terms'] ?? null,
                'sample_available' => (bool) ($attributes['sample_available'] ?? false),
                'notes' => $attributes['notes'] ?? null,
                'status' => TradeQuote::STATUS_DRAFT,
                'conversation_id' => $conversation->id,
            ]);

            $quote->items()->createMany($items);

            $this->audit->record($quote, 'quote.created', $actor, (int) $supplier->id, null, $quote->status);

            return $quote->refresh()->load(['items', 'rfq', 'supplierOrg']);
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(User $actor, TradeQuote $quote, array $attributes): TradeQuote
    {
        $this->assertSupplier($actor, $quote);

        if ($quote->status !== TradeQuote::STATUS_DRAFT) {
            throw ValidationException::withMessages([
                'quote' => ['Only a draft quotation can be edited. Revise a sent quotation instead.'],
            ]);
        }

        $quote->loadMissing('rfq');

        if (array_key_exists('items', $attributes)) {
            $items = $this->normalizeItems($quote->rfq, $attributes['items']);
        }

        $shipping = array_key_exists('shipping_cost', $attributes)
            ? max(0, (int) $attributes['shipping_cost'])
            : (int) $quote->shipping_cost;

        $quote->fill([
            'incoterm' => $attributes['incoterm'] ?? $quote->incoterm,
            'shipping_cost' => $shipping,
            'lead_time_days' => array_key_exists('lead_time_days', $attributes)
                ? max(0, (int) $attributes['lead_time_days'])
                : $quote->lead_time_days,
            'valid_until' => array_key_exists('valid_until', $attributes)
                ? $this->validUntil($attributes['valid_until'])
                : $quote->valid_until,
            'payment_terms' => $attributes['payment_terms'] ?? $quote->payment_terms,
            'sample_available' => array_key_exists('sample_available', $attributes)
                ? (bool) $attributes['sample_available']
                : $quote->sample_available,
            'notes' => $attributes['notes'] ?? $quote->notes,
        ]);

        if (isset($items)) {
            $quote->subtotal = array_sum(array_column($items, 'line_total'));
        }

        $quote->total_amount = (int) $quote->subtotal + $shipping;
        $quote->save();

        if (isset($items)) {
            DB::transaction(function () use ($quote, $items): void {
                $quote->items()->delete();
                $quote->items()->createMany($items);
            });
        }

        $this->audit->record($quote, 'quote.updated', $actor, (int) $quote->supplier_org_id);

        return $quote->refresh()->load(['items', 'rfq', 'supplierOrg']);
    }

    public function send(User $actor, TradeQuote $quote): TradeQuote
    {
        $this->assertSupplier($actor, $quote);

        if ($quote->status !== TradeQuote::STATUS_DRAFT) {
            throw ValidationException::withMessages([
                'quote' => ['Only a draft quotation can be sent.'],
            ]);
        }

        if ($quote->items()->count() === 0) {
            throw ValidationException::withMessages([
                'items' => ['Add at least one item before sending the quotation.'],
            ]);
        }

        $quote->loadMissing('rfq');
        $from = $quote->status;

        $quote = DB::transaction(function () use ($actor, $quote, $from): TradeQuote {
            $quote->forceFill([
                'status' => TradeQuote::STATUS_SENT,
                'sent_at' => now(),
            ])->save();

            if ($quote->supersedes_quote_id !== null) {
                TradeQuote::query()
                    ->whereKey($quote->supersedes_quote_id)
                    ->whereIn('status', [TradeQuote::STATUS_SENT, TradeQuote::STATUS_REVISED])
                    ->update(['status' => TradeQuote::STATUS_REVISED]);
            }

            $this->rfqs->markQuoting($actor, $quote->rfq);
            $this->rfqs->markInviteQuoted($quote->rfq, (int) $quote->supplier_org_id);

            $this->audit->record($quote, 'quote.sent', $actor, (int) $quote->supplier_org_id, $from, $quote->status);

            return $quote;
        });

        $this->notifyBuyer(
            $quote->rfq,
            'trade.quote_received',
            'New quotation received',
            $quote->supplierOrg->name.' quoted '.$this->formatAmount($quote).' for '.$quote->rfq->title.'.',
            ['trade_rfq_id' => $quote->rfq_id, 'trade_quote_id' => $quote->id],
        );

        return $quote->refresh()->load(['items', 'rfq', 'supplierOrg']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function revise(User $actor, TradeQuote $quote, array $attributes): TradeQuote
    {
        $this->assertSupplier($actor, $quote);

        if (! $quote->isSent()) {
            throw ValidationException::withMessages([
                'quote' => ['Only a sent quotation can be revised.'],
            ]);
        }

        if (! $quote->rfq->isAcceptingQuotes()) {
            throw ValidationException::withMessages([
                'rfq' => ['This RFQ is no longer accepting quotations.'],
            ]);
        }

        $existing = $quote->revisions()
            ->where('status', TradeQuote::STATUS_DRAFT)
            ->first();

        if ($existing !== null) {
            return $this->update($actor, $existing, $attributes);
        }

        $quote->loadMissing(['items', 'rfq']);

        return DB::transaction(function () use ($actor, $quote, $attributes): TradeQuote {
            $revision = $quote->revisions()->create([
                'rfq_id' => $quote->rfq_id,
                'supplier_org_id' => $quote->supplier_org_id,
                'created_by' => $actor->id,
                'currency' => $quote->currency,
                'currency_exponent' => $quote->currency_exponent,
                'incoterm' => $attributes['incoterm'] ?? $quote->incoterm,
                'subtotal' => $quote->subtotal,
                'shipping_cost' => $quote->shipping_cost,
                'total_amount' => $quote->total_amount,
                'lead_time_days' => $quote->lead_time_days,
                'valid_until' => $quote->valid_until,
                'payment_terms' => $quote->payment_terms,
                'sample_available' => $quote->sample_available,
                'notes' => $attributes['notes'] ?? $quote->notes,
                'status' => TradeQuote::STATUS_DRAFT,
                'conversation_id' => $quote->conversation_id,
            ]);

            foreach ($quote->items as $item) {
                $revision->items()->create([
                    'rfq_item_id' => $item->rfq_item_id,
                    'line_no' => $item->line_no,
                    'name' => $item->name,
                    'description' => $item->description,
                    'quantity' => $item->quantity,
                    'unit' => $item->unit,
                    'unit_price' => $item->unit_price,
                    'line_total' => $item->line_total,
                    'specs' => $item->specs,
                ]);
            }

            $this->audit->record($revision, 'quote.revised', $actor, (int) $quote->supplier_org_id, null, $revision->status, null, [
                'supersedes_quote_id' => $quote->id,
            ]);

            $revision = $revision->refresh();

            if ($attributes !== []) {
                return $this->update($actor, $revision, $attributes);
            }

            return $revision->load(['items', 'rfq', 'supplierOrg']);
        });
    }

    public function withdraw(User $actor, TradeQuote $quote): TradeQuote
    {
        $this->assertSupplier($actor, $quote);

        if (! in_array($quote->status, [TradeQuote::STATUS_DRAFT, TradeQuote::STATUS_SENT, TradeQuote::STATUS_REVISED], true)) {
            throw ValidationException::withMessages([
                'quote' => ['This quotation can no longer be withdrawn.'],
            ]);
        }

        $from = $quote->status;
        $quote->forceFill([
            'status' => TradeQuote::STATUS_WITHDRAWN,
            'withdrawn_at' => now(),
        ])->save();

        $this->audit->record($quote, 'quote.withdrawn', $actor, (int) $quote->supplier_org_id, $from, $quote->status);

        return $quote->refresh();
    }

    public function reject(User $actor, TradeQuote $quote, ?string $reason = null): TradeQuote
    {
        $quote->loadMissing('rfq');
        $this->assertBuyerApprover($actor, $quote->rfq);

        if (! $quote->isSent()) {
            throw ValidationException::withMessages([
                'quote' => ['Only a sent quotation can be rejected.'],
            ]);
        }

        $from = $quote->status;
        $quote->forceFill([
            'status' => TradeQuote::STATUS_REJECTED,
            'rejected_at' => now(),
            'rejection_reason' => $reason,
        ])->save();

        $this->audit->record($quote, 'quote.rejected', $actor, $this->rfqs->organizationId($quote->rfq), $from, $quote->status, $reason);

        $this->notifications->notifyMany(
            $this->access->activeUserIds((int) $quote->supplier_org_id),
            'trade.quote_rejected',
            'Quotation rejected',
            'Your quotation for '.$quote->rfq->title.' was rejected.',
            ['trade_rfq_id' => $quote->rfq_id, 'trade_quote_id' => $quote->id],
        );

        return $quote->refresh();
    }

    public function accept(User $actor, TradeQuote $quote): TradeQuote
    {
        $quote->loadMissing('rfq');
        $this->assertBuyerApprover($actor, $quote->rfq);

        if (! $quote->canBeAccepted()) {
            throw ValidationException::withMessages([
                'quote' => $quote->isExpired()
                    ? ['This quotation has expired.']
                    : ['This quotation cannot be accepted in its current state.'],
            ]);
        }

        $isMySql = DB::connection()->getDriverName() === 'mysql';

        $quote = DB::transaction(function () use ($actor, $quote, $isMySql): TradeQuote {
            $rfq = TradeRfq::query()->whereKey($quote->rfq_id)->lockForUpdate()->firstOrFail();
            $quote = TradeQuote::query()->whereKey($quote->getKey())->lockForUpdate()->firstOrFail();

            if ($rfq->awarded_quote_id !== null || $rfq->status === TradeRfq::STATUS_AWARDED) {
                throw ValidationException::withMessages([
                    'rfq' => ['This RFQ has already been awarded.'],
                ]);
            }

            if (! $rfq->isAcceptingQuotes()) {
                throw ValidationException::withMessages([
                    'rfq' => ['This RFQ is no longer accepting awards.'],
                ]);
            }

            if (! $quote->canBeAccepted()) {
                throw ValidationException::withMessages([
                    'quote' => ['This quotation is no longer valid.'],
                ]);
            }

            $from = $quote->status;

            if (! $isMySql) {
                $quote->forceFill(['accepted_rfq_id' => $rfq->id]);
            }

            $quote->forceFill([
                'status' => TradeQuote::STATUS_ACCEPTED,
                'accepted_at' => now(),
                'accepted_by' => $actor->id,
            ]);

            try {
                $quote->save();
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages([
                    'rfq' => ['Another quotation was already awarded for this RFQ.'],
                ]);
            }

            $rfq->quotes()
                ->whereKeyNot($quote->id)
                ->whereIn('status', [TradeQuote::STATUS_SENT, TradeQuote::STATUS_REVISED])
                ->update([
                    'status' => TradeQuote::STATUS_REJECTED,
                    'rejected_at' => now(),
                    'rejection_reason' => 'RFQ awarded to another supplier.',
                ]);

            TradeNegotiation::query()
                ->where('rfq_id', $rfq->id)
                ->whereIn('status', [TradeNegotiation::STATUS_OPEN, TradeNegotiation::STATUS_COUNTER_OFFERED])
                ->update([
                    'status' => TradeNegotiation::STATUS_CLOSED,
                    'closed_at' => now(),
                    'closed_by' => $actor->id,
                ]);

            $rfqFrom = $rfq->status;
            $rfq->forceFill([
                'status' => TradeRfq::STATUS_AWARDED,
                'awarded_quote_id' => $quote->id,
                'closed_at' => now(),
                'closed_by' => $actor->id,
                'close_reason' => 'Awarded to '.$quote->supplierOrg()->value('name'),
            ])->save();

            $this->audit->record($quote, 'quote.accepted', $actor, $this->rfqs->organizationId($rfq), $from, $quote->status);
            $this->audit->record($rfq, 'rfq.awarded', $actor, $this->rfqs->organizationId($rfq), $rfqFrom, $rfq->status, null, [
                'awarded_quote_id' => $quote->id,
            ]);

            $this->orders->createFromQuote($actor, $quote, $rfq);

            return $quote;
        });

        $this->notifyBuyer(
            $quote->rfq,
            'trade.quote_awarded',
            'RFQ awarded',
            'The RFQ '.$quote->rfq->title.' was awarded to '.$quote->supplierOrg->name.'.',
            ['trade_rfq_id' => $quote->rfq_id, 'trade_quote_id' => $quote->id],
        );

        $this->notifications->notifyMany(
            $this->access->activeUserIds((int) $quote->supplier_org_id),
            'trade.quote_accepted',
            'Quotation accepted',
            'Your quotation for '.$quote->rfq->title.' was accepted.',
            ['trade_rfq_id' => $quote->rfq_id, 'trade_quote_id' => $quote->id],
        );

        return $quote->refresh()->load(['items', 'rfq', 'supplierOrg', 'order']);
    }

    private function supplierHasInvite(TradeRfq $rfq, int $supplierOrganizationId): bool
    {
        return $rfq->invites()
            ->where('supplier_org_id', $supplierOrganizationId)
            ->whereIn('status', [
                TradeRfqInvite::STATUS_INVITED,
                TradeRfqInvite::STATUS_VIEWED,
                TradeRfqInvite::STATUS_QUOTED,
            ])
            ->exists();
    }

    private function assertSupplier(User $actor, TradeQuote $quote): void
    {
        $organization = TradeOrganization::query()->find($quote->supplier_org_id);

        if ($organization === null || ! $this->access->canSell($actor, $organization)) {
            abort(403, 'Only the quoting supplier can manage this quotation.');
        }
    }

    private function assertBuyerApprover(User $actor, TradeRfq $rfq): void
    {
        if ((int) $rfq->buyer_user_id === (int) $actor->id) {
            return;
        }

        if ($rfq->buyer_org_id !== null) {
            $organization = TradeOrganization::query()->find($rfq->buyer_org_id);

            if ($organization !== null && $this->access->canApprove($actor, $organization)) {
                return;
            }
        }

        abort(403, 'Only the buying organization can award this RFQ.');
    }

    /**
     * @param  list<array<string, mixed>>  $rawItems
     * @return list<array<string, mixed>>
     */
    private function normalizeItems(TradeRfq $rfq, array $rawItems): array
    {
        if ($rawItems === []) {
            throw ValidationException::withMessages([
                'items' => ['Add at least one priced item to the quotation.'],
            ]);
        }

        $rfqItemIds = $rfq->items()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $items = [];

        foreach (array_values($rawItems) as $index => $item) {
            $name = trim((string) ($item['name'] ?? ''));
            $quantity = (int) ($item['quantity'] ?? 0);
            $unitPrice = (int) ($item['unit_price'] ?? 0);

            if ($name === '' || $quantity < 1 || $unitPrice < 1) {
                throw ValidationException::withMessages([
                    "items.$index" => ['Each quoted item needs a name, quantity and positive unit price.'],
                ]);
            }

            $rfqItemId = isset($item['rfq_item_id']) ? (int) $item['rfq_item_id'] : null;

            if ($rfqItemId !== null && ! in_array($rfqItemId, $rfqItemIds, true)) {
                throw ValidationException::withMessages([
                    "items.$index.rfq_item_id" => ['That item does not belong to this RFQ.'],
                ]);
            }

            $items[] = [
                'rfq_item_id' => $rfqItemId,
                'line_no' => $index + 1,
                'name' => $name,
                'description' => $item['description'] ?? null,
                'quantity' => $quantity,
                'unit' => $item['unit'] ?? null,
                'unit_price' => $unitPrice,
                'line_total' => $quantity * $unitPrice,
                'specs' => $item['specs'] ?? null,
            ];
        }

        return $items;
    }

    private function validUntil(mixed $value): Carbon
    {
        $days = max(1, (int) config('atutu.trades.rfq.quote_validity_days', 14));

        $date = $value === null || $value === ''
            ? now()->addDays($days)
            : Carbon::parse($value);

        if ($date->isPast()) {
            throw ValidationException::withMessages([
                'valid_until' => ['The quotation validity date must be in the future.'],
            ]);
        }

        return $date;
    }

    private function notifyBuyer(TradeRfq $rfq, string $type, string $title, string $body, array $data): void
    {
        $ids = collect([(int) $rfq->buyer_user_id]);

        if ($rfq->buyer_org_id !== null) {
            $ids = $ids->merge($this->access->activeUserIds((int) $rfq->buyer_org_id));
        }

        $this->notifications->notifyMany($ids->unique()->values(), $type, $title, $body, $data);
    }

    private function formatAmount(TradeQuote $quote): string
    {
        $exponent = (int) $quote->currency_exponent;
        $amount = $exponent > 0
            ? number_format($quote->total_amount / (10 ** $exponent), $exponent)
            : number_format((int) $quote->total_amount);

        return $quote->currency.' '.$amount;
    }
}
