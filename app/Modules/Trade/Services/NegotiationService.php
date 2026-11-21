<?php

namespace App\Modules\Trade\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Trade\Models\TradeNegotiation;
use App\Modules\Trade\Models\TradeNegotiationOffer;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeQuote;
use App\Modules\Trade\Models\TradeRfq;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class NegotiationService
{
    public function __construct(
        private readonly TradeAccessService $access,
        private readonly TradeAuditService $audit,
        private readonly TradeConversationService $conversations,
        private readonly RfqService $rfqs,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function open(User $actor, TradeQuote $quote, array $attributes = []): TradeNegotiation
    {
        $quote->loadMissing(['rfq', 'supplierOrg']);

        if (! $quote->isSent()) {
            throw ValidationException::withMessages([
                'quote' => ['Only a sent quotation can be negotiated.'],
            ]);
        }

        if (in_array($quote->rfq->status, [TradeRfq::STATUS_AWARDED, TradeRfq::STATUS_CLOSED, TradeRfq::STATUS_CANCELLED], true)) {
            throw ValidationException::withMessages([
                'rfq' => ['This RFQ is closed for negotiation.'],
            ]);
        }

        $side = $this->sideFor($actor, $quote->rfq, (int) $quote->supplier_org_id);

        if ($side === null) {
            abort(403, 'Only the buyer or the quoting supplier can open a negotiation.');
        }

        $subject = (string) ($attributes['subject'] ?? TradeNegotiation::SUBJECT_PRICE);

        if (! in_array($subject, TradeNegotiation::SUBJECTS, true)) {
            throw ValidationException::withMessages([
                'subject' => ['Choose a valid negotiation subject.'],
            ]);
        }

        $existing = TradeNegotiation::query()
            ->where('quote_id', $quote->id)
            ->whereIn('status', [TradeNegotiation::STATUS_OPEN, TradeNegotiation::STATUS_COUNTER_OFFERED])
            ->first();

        if ($existing !== null) {
            return $existing->load('offers');
        }

        $negotiation = DB::transaction(function () use ($actor, $quote, $subject): TradeNegotiation {
            $negotiation = TradeNegotiation::query()->create([
                'rfq_id' => $quote->rfq_id,
                'quote_id' => $quote->id,
                'buyer_org_id' => $quote->rfq->buyer_org_id,
                'supplier_org_id' => $quote->supplier_org_id,
                'conversation_id' => $quote->conversation_id ?? $this->conversations->forRfq($quote->rfq)->id,
                'subject' => $subject,
                'status' => TradeNegotiation::STATUS_OPEN,
                'opened_by' => $actor->id,
                'opened_at' => now(),
            ]);

            $this->rfqs->markQuoting($actor, $quote->rfq);

            if ($quote->rfq->status !== TradeRfq::STATUS_NEGOTIATING) {
                $from = $quote->rfq->status;
                $quote->rfq->forceFill(['status' => TradeRfq::STATUS_NEGOTIATING])->save();
                $this->audit->record($quote->rfq, 'rfq.negotiating', $actor, $this->rfqs->organizationId($quote->rfq), $from, $quote->rfq->status);
            }

            $this->audit->record($negotiation, 'negotiation.opened', $actor, (int) ($quote->rfq->buyer_org_id ?? $quote->supplier_org_id), null, $negotiation->status, null, [
                'quote_id' => $quote->id,
                'subject' => $subject,
            ]);

            return $negotiation;
        });

        if (! empty($attributes['offer']) && is_array($attributes['offer'])) {
            $this->addOffer($actor, $negotiation, $attributes['offer']);
        }

        return $negotiation->refresh()->load(['offers', 'quote', 'rfq']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function addOffer(User $actor, TradeNegotiation $negotiation, array $attributes): TradeNegotiationOffer
    {
        if (! $negotiation->isOpen()) {
            throw ValidationException::withMessages([
                'negotiation' => ['This negotiation is closed.'],
            ]);
        }

        $negotiation->loadMissing(['rfq', 'quote']);

        $side = $this->sideFor($actor, $negotiation->rfq, (int) $negotiation->supplier_org_id);

        if ($side === null) {
            abort(403, 'Only the buyer or the supplier can send negotiation offers.');
        }

        $type = (string) ($attributes['type'] ?? TradeNegotiationOffer::TYPE_COUNTER_OFFER);

        if (! in_array($type, [TradeNegotiationOffer::TYPE_COUNTER_OFFER, TradeNegotiationOffer::TYPE_MESSAGE], true)) {
            throw ValidationException::withMessages([
                'type' => ['Use accept or decline endpoints for those actions.'],
            ]);
        }

        $unitPrice = isset($attributes['unit_price']) ? (int) $attributes['unit_price'] : null;
        $quantity = isset($attributes['quantity']) ? (int) $attributes['quantity'] : null;

        if ($unitPrice !== null && $unitPrice < 1) {
            throw ValidationException::withMessages([
                'unit_price' => ['The offered unit price must be positive.'],
            ]);
        }

        if ($quantity !== null && $quantity < 1) {
            throw ValidationException::withMessages([
                'quantity' => ['The offered quantity must be positive.'],
            ]);
        }

        if ($type === TradeNegotiationOffer::TYPE_COUNTER_OFFER && $unitPrice === null && $quantity === null) {
            throw ValidationException::withMessages([
                'offer' => ['A counter offer needs a price or a quantity.'],
            ]);
        }

        $currency = (string) ($negotiation->quote?->currency ?? $negotiation->rfq->currency);
        $exponent = (int) ($negotiation->quote?->currency_exponent ?? $negotiation->rfq->currency_exponent);

        $offer = DB::transaction(function () use ($actor, $negotiation, $attributes, $side, $type, $unitPrice, $quantity, $currency, $exponent): TradeNegotiationOffer {
            $negotiation->offers()
                ->where('status', TradeNegotiationOffer::STATUS_PENDING)
                ->update([
                    'status' => TradeNegotiationOffer::STATUS_WITHDRAWN,
                    'responded_at' => now(),
                    'updated_at' => now(),
                ]);

            $offer = $negotiation->offers()->create([
                'quote_id' => $negotiation->quote_id,
                'user_id' => $actor->id,
                'organization_id' => $side === TradeNegotiationOffer::SIDE_BUYER
                    ? $negotiation->buyer_org_id
                    : $negotiation->supplier_org_id,
                'side' => $side,
                'type' => $type,
                'unit_price' => $unitPrice,
                'quantity' => $quantity,
                'delivery_days' => isset($attributes['delivery_days']) ? max(0, (int) $attributes['delivery_days']) : null,
                'payment_terms' => $attributes['payment_terms'] ?? null,
                'incoterm' => $attributes['incoterm'] ?? null,
                'currency' => $currency,
                'currency_exponent' => $exponent,
                'total_amount' => $unitPrice !== null && $quantity !== null ? $unitPrice * $quantity : null,
                'notes' => $attributes['notes'] ?? null,
                'status' => TradeNegotiationOffer::STATUS_PENDING,
            ]);

            $negotiation->forceFill([
                'status' => TradeNegotiation::STATUS_COUNTER_OFFERED,
                'last_offer_id' => $offer->id,
            ])->save();

            $this->audit->record($offer, 'negotiation.offer_sent', $actor, (int) ($offer->organization_id ?? 0), null, $offer->status, null, [
                'side' => $side,
                'type' => $type,
            ]);

            return $offer;
        });

        $this->notifyCounterpart($negotiation, $side, 'trade.negotiation_offer', 'New negotiation offer', $this->offerSummary($offer));

        return $offer->refresh()->load(['user', 'organization']);
    }

    public function accept(User $actor, TradeNegotiation $negotiation, TradeNegotiationOffer $offer): TradeNegotiation
    {
        $this->assertOfferBelongs($negotiation, $offer);
        $this->assertOpen($negotiation);

        if (! $offer->isPending()) {
            throw ValidationException::withMessages([
                'offer' => ['This offer is no longer open.'],
            ]);
        }

        $negotiation->loadMissing(['rfq', 'quote']);
        $side = $this->sideFor($actor, $negotiation->rfq, (int) $negotiation->supplier_org_id);

        if ($side === null || $side === $offer->side) {
            throw ValidationException::withMessages([
                'offer' => ['Only the other party can accept this offer.'],
            ]);
        }

        $negotiation = DB::transaction(function () use ($actor, $negotiation, $offer, $side): TradeNegotiation {
            $offer->forceFill([
                'status' => TradeNegotiationOffer::STATUS_ACCEPTED,
                'responded_at' => now(),
            ])->save();

            $negotiation->offers()
                ->whereKeyNot($offer->id)
                ->where('status', TradeNegotiationOffer::STATUS_PENDING)
                ->update([
                    'status' => TradeNegotiationOffer::STATUS_DECLINED,
                    'responded_at' => now(),
                    'updated_at' => now(),
                ]);

            $negotiation->forceFill([
                'status' => TradeNegotiation::STATUS_ACCEPTED,
                'accepted_offer_id' => $offer->id,
                'closed_at' => now(),
                'closed_by' => $actor->id,
            ])->save();

            $this->audit->record($negotiation, 'negotiation.accepted', $actor, (int) ($negotiation->buyer_org_id ?? 0), null, $negotiation->status, null, [
                'offer_id' => $offer->id,
                'side' => $side,
            ]);

            return $negotiation;
        });

        $this->notifyCounterpart($negotiation, $offer->side, 'trade.negotiation_accepted', 'Negotiation accepted', 'The negotiation for '.$negotiation->rfq->title.' was accepted.');

        return $negotiation->refresh()->load(['offers', 'quote', 'rfq']);
    }

    public function decline(User $actor, TradeNegotiation $negotiation, TradeNegotiationOffer $offer, ?string $reason = null): TradeNegotiation
    {
        $this->assertOfferBelongs($negotiation, $offer);
        $this->assertOpen($negotiation);

        $negotiation->loadMissing(['rfq']);
        $side = $this->sideFor($actor, $negotiation->rfq, (int) $negotiation->supplier_org_id);

        if ($side === null || $side === $offer->side) {
            throw ValidationException::withMessages([
                'offer' => ['Only the other party can decline this offer.'],
            ]);
        }

        $negotiation = DB::transaction(function () use ($actor, $negotiation, $offer, $reason): TradeNegotiation {
            $offer->forceFill([
                'status' => TradeNegotiationOffer::STATUS_DECLINED,
                'responded_at' => now(),
            ])->save();

            $negotiation->forceFill([
                'status' => TradeNegotiation::STATUS_DECLINED,
                'closed_at' => now(),
                'closed_by' => $actor->id,
            ])->save();

            $this->audit->record($negotiation, 'negotiation.declined', $actor, (int) ($negotiation->buyer_org_id ?? 0), null, $negotiation->status, $reason, [
                'offer_id' => $offer->id,
            ]);

            return $negotiation;
        });

        $this->notifyCounterpart($negotiation, $offer->side, 'trade.negotiation_declined', 'Negotiation declined', $reason ?? 'The negotiation was declined.');

        return $negotiation->refresh()->load(['offers', 'quote', 'rfq']);
    }

    public function close(User $actor, TradeNegotiation $negotiation): TradeNegotiation
    {
        $negotiation->loadMissing('rfq');

        if ($this->sideFor($actor, $negotiation->rfq, (int) $negotiation->supplier_org_id) === null) {
            abort(403);
        }

        if (! $negotiation->isOpen()) {
            return $negotiation->refresh();
        }

        $negotiation->forceFill([
            'status' => TradeNegotiation::STATUS_CLOSED,
            'closed_at' => now(),
            'closed_by' => $actor->id,
        ])->save();

        $this->audit->record($negotiation, 'negotiation.closed', $actor, (int) ($negotiation->buyer_org_id ?? 0), null, $negotiation->status);

        return $negotiation->refresh();
    }

    private function sideFor(User $actor, TradeRfq $rfq, int $supplierOrganizationId): ?string
    {
        if ((int) $rfq->buyer_user_id === (int) $actor->id) {
            return TradeNegotiationOffer::SIDE_BUYER;
        }

        if ($rfq->buyer_org_id !== null) {
            $buyerOrg = TradeOrganization::query()->find($rfq->buyer_org_id);

            if ($buyerOrg !== null
                && ($this->access->canBuy($actor, $buyerOrg) || $this->access->canApprove($actor, $buyerOrg))) {
                return TradeNegotiationOffer::SIDE_BUYER;
            }
        }

        if ($negotiationSupplierOrg = TradeOrganization::query()->find($supplierOrganizationId)) {
            if ($this->access->canSell($actor, $negotiationSupplierOrg)) {
                return TradeNegotiationOffer::SIDE_SUPPLIER;
            }
        }

        return null;
    }

    private function assertOpen(TradeNegotiation $negotiation): void
    {
        if (! $negotiation->isOpen()) {
            throw ValidationException::withMessages([
                'negotiation' => ['This negotiation is closed.'],
            ]);
        }
    }

    private function assertOfferBelongs(TradeNegotiation $negotiation, TradeNegotiationOffer $offer): void
    {
        if ((int) $offer->negotiation_id !== (int) $negotiation->id) {
            abort(404);
        }
    }

    private function notifyCounterpart(TradeNegotiation $negotiation, string $fromSide, string $type, string $title, string $body): void
    {
        $negotiation->loadMissing('rfq');

        $ids = collect();

        if ($fromSide === TradeNegotiationOffer::SIDE_SUPPLIER) {
            $ids->push((int) $negotiation->rfq->buyer_user_id);

            if ($negotiation->buyer_org_id !== null) {
                $ids = $ids->merge($this->access->activeUserIds((int) $negotiation->buyer_org_id));
            }
        } elseif ($negotiation->supplier_org_id !== null) {
            $ids = $ids->merge($this->access->activeUserIds((int) $negotiation->supplier_org_id));
        }

        $this->notifications->notifyMany(
            $ids->filter(fn (int $id) => $id > 0)->unique()->values(),
            $type,
            $title,
            $body,
            ['trade_rfq_id' => $negotiation->rfq_id, 'trade_negotiation_id' => $negotiation->id],
        );
    }

    private function offerSummary(TradeNegotiationOffer $offer): string
    {
        $parts = [];

        if ($offer->unit_price !== null) {
            $parts[] = 'unit price '.Money::format((int) $offer->unit_price, $offer->currency);
        }

        if ($offer->quantity !== null) {
            $parts[] = 'quantity '.number_format((int) $offer->quantity);
        }

        return $parts === [] ? 'A new message was posted.' : 'Counter offer: '.implode(', ', $parts).'.';
    }
}
