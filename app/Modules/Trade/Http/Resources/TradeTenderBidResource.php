<?php

namespace App\Modules\Trade\Http\Resources;

use App\Modules\Trade\Models\TradeTenderBid;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TradeTenderBid
 */
class TradeTenderBidResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'tender_id' => $this->tender_id,
            'supplier_org_id' => $this->supplier_org_id,
            'submitted_by' => $this->submitted_by,
            'status' => $this->status,
            'currency' => $this->currency,
            'currency_exponent' => (int) $this->currency_exponent,
            'total_amount' => (int) $this->total_amount,
            'lead_time_days' => $this->lead_time_days,
            'validity_days' => $this->validity_days,
            'bid_bond_status' => $this->bid_bond_status,
            'technical_score' => $this->technical_score === null ? null : (float) $this->technical_score,
            'financial_score' => $this->financial_score === null ? null : (float) $this->financial_score,
            'total_score' => $this->total_score === null ? null : (float) $this->total_score,
            'submitted_at' => optional($this->submitted_at)->toIso8601String(),
            'opened_at' => optional($this->opened_at)->toIso8601String(),
            'withdrawn_at' => optional($this->withdrawn_at)->toIso8601String(),
            'withdraw_reason' => $this->withdraw_reason,
            'notes' => $this->notes,
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item) => [
                'id' => $item->id,
                'lot_id' => $item->lot_id,
                'lot_no' => $item->relationLoaded('lot') && $item->lot !== null ? (int) $item->lot->lot_no : null,
                'lot_title' => $item->relationLoaded('lot') && $item->lot !== null ? $item->lot->title : null,
                'quantity' => (int) $item->quantity,
                'unit_price' => (int) $item->unit_price,
                'line_total' => (int) $item->line_total,
                'lead_time_days' => $item->lead_time_days,
                'specs' => $item->specs,
            ])->values()->all()),
            'supplier' => $this->whenLoaded('supplierOrg', fn () => $this->supplierOrg === null ? null : [
                'id' => $this->supplierOrg->id,
                'name' => $this->supplierOrg->name,
                'slug' => $this->supplierOrg->slug,
                'country_code' => $this->supplierOrg->country_code,
                'logo_url' => $this->supplierOrg->logo_url,
                'verification_status' => $this->supplierOrg->verification_status,
                'is_verified' => $this->supplierOrg->isVerified(),
            ]),
            'tender' => $this->whenLoaded('tender', fn () => $this->tender === null ? null : [
                'id' => $this->tender->id,
                'number' => $this->tender->number,
                'title' => $this->tender->title,
                'status' => $this->tender->status,
                'currency' => $this->tender->currency,
                'currency_exponent' => (int) $this->tender->currency_exponent,
                'submission_deadline_at' => optional($this->tender->submission_deadline_at)->toIso8601String(),
                'opened_at' => optional($this->tender->opened_at)->toIso8601String(),
            ]),
            'evaluations' => $this->whenLoaded('evaluations', fn () => $this->evaluations->map(fn ($evaluation) => [
                'id' => $evaluation->id,
                'committee_user_id' => $evaluation->committee_user_id,
                'technical_score' => (float) $evaluation->technical_score,
                'financial_score' => $evaluation->financial_score === null ? null : (float) $evaluation->financial_score,
                'conflict_declared' => (bool) $evaluation->conflict_declared,
                'submitted_at' => optional($evaluation->submitted_at)->toIso8601String(),
            ])->values()->all()),
            'created_at' => optional($this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
