<?php

namespace App\Modules\Trade\Http\Resources;

use App\Modules\Trade\Models\TradeOrder;
use App\Modules\Trade\Models\TradeOrganization;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TradeOrder
 */
class TradeOrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'mode' => $this->mode,
            'source_type' => $this->source_type,
            'source_id' => $this->source_id,
            'quote_id' => $this->quote_id,
            'tender_id' => $this->tender_id,
            'tender_bid_id' => $this->tender_bid_id,
            'g2g_agreement_id' => $this->g2g_agreement_id,
            'contract_id' => $this->contract_id,
            'buyer_org_id' => $this->buyer_org_id,
            'seller_org_id' => $this->seller_org_id,
            'buyer_user_id' => $this->buyer_user_id,
            'seller_user_id' => $this->seller_user_id,
            'currency' => $this->currency,
            'currency_exponent' => (int) $this->currency_exponent,
            'subtotal' => (int) $this->subtotal,
            'shipping_fee' => (int) $this->shipping_fee,
            'insurance_fee' => (int) $this->insurance_fee,
            'inspection_fee' => (int) $this->inspection_fee,
            'discount_total' => (int) $this->discount_total,
            'total' => (int) $this->total,
            'deposit_amount' => (int) $this->deposit_amount,
            'balance_amount' => (int) $this->balance_amount,
            'commission_bps' => (int) $this->commission_bps,
            'commission_amount' => (int) $this->commission_amount,
            'incoterm' => $this->incoterm,
            'payment_terms' => $this->payment_terms,
            'shipping_method' => $this->shipping_method,
            'destination_country' => $this->destination_country,
            'destination_city' => $this->destination_city,
            'destination_address' => $this->destination_address,
            'status' => $this->status,
            'payment_status' => $this->payment_status,
            'escrow_status' => $this->escrow_status,
            'requires_approval' => (bool) $this->requires_approval,
            'is_government' => $this->isGovernment(),
            'can_be_cancelled' => $this->canBeCancelled(),
            'is_fundable' => $this->isFundable(),
            'placed_at' => optional($this->placed_at)->toIso8601String(),
            'approved_at' => optional($this->approved_at)->toIso8601String(),
            'funded_at' => optional($this->funded_at)->toIso8601String(),
            'processing_at' => optional($this->processing_at)->toIso8601String(),
            'shipped_at' => optional($this->shipped_at)->toIso8601String(),
            'delivered_at' => optional($this->delivered_at)->toIso8601String(),
            'accepted_at' => optional($this->accepted_at)->toIso8601String(),
            'completed_at' => optional($this->completed_at)->toIso8601String(),
            'cancelled_at' => optional($this->cancelled_at)->toIso8601String(),
            'cancel_reason' => $this->cancel_reason,
            'expected_ship_at' => optional($this->expected_ship_at)->toIso8601String(),
            'counterparty_approved_at' => optional($this->counterparty_approved_at)->toIso8601String(),
            'grn_recorded_at' => optional($this->grn_recorded_at)->toIso8601String(),
            'treasury_reference' => $this->treasury_reference,
            'treasury_paid_at' => optional($this->treasury_paid_at)->toIso8601String(),
            'notes' => $this->notes,
            'buyer_org' => $this->whenLoaded('buyerOrg', fn () => $this->organizationSummary($this->buyerOrg)),
            'seller_org' => $this->whenLoaded('sellerOrg', fn () => $this->organizationSummary($this->sellerOrg)),
            'quote' => $this->whenLoaded('quote', fn () => $this->quote === null ? null : [
                'id' => $this->quote->id,
                'rfq_id' => $this->quote->rfq_id,
                'status' => $this->quote->status,
                'total_amount' => (int) $this->quote->total_amount,
            ]),
            'contract' => $this->whenLoaded('contract', fn () => $this->contract === null
                ? null
                : (new TradeContractResource($this->contract))->resolve($request)),
            'tender' => $this->whenLoaded('tender', fn () => $this->tender === null ? null : [
                'id' => $this->tender->id,
                'number' => $this->tender->number,
                'title' => $this->tender->title,
                'status' => $this->tender->status,
            ]),
            'tender_bid' => $this->whenLoaded('tenderBid', fn () => $this->tenderBid === null ? null : [
                'id' => $this->tenderBid->id,
                'supplier_org_id' => $this->tenderBid->supplier_org_id,
                'status' => $this->tenderBid->status,
                'total_amount' => (int) $this->tenderBid->total_amount,
            ]),
            'g2g_agreement' => $this->whenLoaded('g2gAgreement', fn () => $this->g2gAgreement === null ? null : [
                'id' => $this->g2gAgreement->id,
                'number' => $this->g2gAgreement->number,
                'title' => $this->g2gAgreement->title,
                'status' => $this->g2gAgreement->status,
                'ceiling_amount' => (int) $this->g2gAgreement->ceiling_amount,
                'consumed_amount' => (int) $this->g2gAgreement->consumed_amount,
            ]),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item) => [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'quote_item_id' => $item->quote_item_id,
                'line_no' => (int) $item->line_no,
                'name' => $item->name,
                'sku' => $item->sku,
                'description' => $item->description,
                'specs' => $item->specs,
                'quantity' => (int) $item->quantity,
                'unit' => $item->unit,
                'unit_price' => (int) $item->unit_price,
                'line_total' => (int) $item->line_total,
                'hs_code' => $item->hs_code,
                'origin_country' => $item->origin_country,
            ])->values()->all()),
            'milestones' => $this->whenLoaded('milestones', fn () => $this->milestones->map(fn ($milestone) => [
                'id' => $milestone->id,
                'sequence' => (int) $milestone->sequence,
                'milestone_key' => $milestone->milestone_key,
                'title' => $milestone->title,
                'percent_bps' => (int) $milestone->percent_bps,
                'amount' => (int) $milestone->amount,
                'due_at' => optional($milestone->due_at)->toIso8601String(),
                'status' => $milestone->status,
                'completed_at' => optional($milestone->completed_at)->toIso8601String(),
                'evidence' => $milestone->evidence,
            ])->values()->all()),
            'escrow' => $this->whenLoaded('escrowHold', fn () => $this->escrowHold === null ? null : [
                'id' => $this->escrowHold->id,
                'amount' => (int) $this->escrowHold->amount,
                'released_amount' => (int) $this->escrowHold->released_amount,
                'refunded_amount' => (int) $this->escrowHold->refunded_amount,
                'remaining' => $this->escrowHold->remaining(),
                'commission_bps' => (int) $this->escrowHold->commission_bps,
                'commission_amount' => (int) $this->escrowHold->commission_amount,
                'status' => $this->escrowHold->status,
                'funded_at' => optional($this->escrowHold->funded_at)->toIso8601String(),
                'frozen_at' => optional($this->escrowHold->frozen_at)->toIso8601String(),
                'freeze_reason' => $this->escrowHold->freeze_reason,
                'closed_at' => optional($this->escrowHold->closed_at)->toIso8601String(),
                'entries' => $this->escrowHold->relationLoaded('entries')
                    ? $this->escrowHold->entries->map(fn ($entry) => [
                        'id' => $entry->id,
                        'type' => $entry->type,
                        'amount' => (int) $entry->amount,
                        'milestone_id' => $entry->milestone_id,
                        'wallet_transaction_id' => $entry->wallet_transaction_id,
                        'note' => $entry->note,
                        'created_at' => optional($entry->created_at)->toIso8601String(),
                    ])->values()->all()
                    : null,
            ]),
            'shipments' => $this->whenLoaded('shipments', fn () => TradeShipmentResource::collection($this->shipments)->resolve($request)),
            'disputes' => $this->whenLoaded('disputes', fn () => TradeDisputeResource::collection($this->disputes)->resolve($request)),
            'reviews' => $this->whenLoaded('reviews', fn () => $this->reviews->map(fn ($review) => [
                'id' => $review->id,
                'reviewer_user_id' => $review->reviewer_user_id,
                'reviewer_org_id' => $review->reviewer_org_id,
                'reviewee_org_id' => $review->reviewee_org_id,
                'rating' => (int) $review->rating,
                'body' => $review->body,
                'reply_body' => $review->reply_body,
                'created_at' => optional($review->created_at)->toIso8601String(),
            ])->values()->all()),
            'created_at' => optional($this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function organizationSummary(?TradeOrganization $organization): ?array
    {
        if ($organization === null) {
            return null;
        }

        return [
            'id' => $organization->id,
            'name' => $organization->name,
            'slug' => $organization->slug,
            'country_code' => $organization->country_code,
            'logo_url' => $organization->logo_url,
            'verification_status' => $organization->verification_status,
            'is_verified' => $organization->isVerified(),
        ];
    }
}
