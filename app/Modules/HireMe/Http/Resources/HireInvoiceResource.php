<?php

namespace App\Modules\HireMe\Http\Resources;

use App\Modules\HireMe\Models\HireInvoice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin HireInvoice
 */
class HireInvoiceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $isCustomer = $viewer !== null && $this->customer_id === $viewer->id;
        $isProfessional = $viewer !== null && $this->professional_id === $viewer->id;
        $isParticipant = $isCustomer || $isProfessional;
        $payment = $this->relationLoaded('payment') ? $this->payment : null;
        $hasReview = $this->relationLoaded('review') && $this->review !== null;

        return [
            'id' => $this->id,
            'number' => $this->number,
            'sequence' => (int) $this->sequence,
            'service_request_id' => $this->service_request_id,
            'request_id' => $this->service_request_id,
            'job_type' => $this->job_type,
            'settlement_plan' => $this->settlement_plan,
            'currency' => $this->currency,
            'items' => $this->items ?? [],
            'subtotal' => (int) $this->subtotal,
            'platform_fee' => (int) $this->platform_fee,
            'total' => (int) $this->total,
            'commission_bps' => (int) $this->commission_bps,
            'commission_status' => $this->commission_status,
            'professional_payout' => $isProfessional ? (int) $this->professional_payout : null,
            'status' => $this->status,
            'payment_channel' => $this->payment_channel,
            'issued_at' => optional($this->issued_at)->toIso8601String(),
            'due_at' => optional($this->due_at)->toIso8601String(),
            'customer_sent_at' => optional($this->customer_sent_at)->toIso8601String(),
            'professional_received_at' => optional($this->professional_received_at)->toIso8601String(),
            'paid_at' => optional($this->paid_at)->toIso8601String(),
            'disputed_at' => optional($this->disputed_at)->toIso8601String(),
            'voided_at' => optional($this->voided_at)->toIso8601String(),
            'void_reason' => $this->void_reason,
            'period_start' => optional($this->period_start)->toIso8601String(),
            'period_end' => optional($this->period_end)->toIso8601String(),
            'session_ids' => $this->whenLoaded('sessions', fn () => $this->sessions
                ->pluck('id')
                ->values()
                ->all()),
            'payment' => ($isParticipant && $payment !== null)
                ? [
                    'id' => $payment->id,
                    'gateway' => $payment->gateway,
                    'status' => $payment->status,
                    'channel_reference' => $payment->channel_reference,
                    'receipt_path' => $payment->receipt_path,
                    'reported_at' => optional($payment->reported_at)->toIso8601String(),
                    'confirmed_at' => optional($payment->confirmed_at)->toIso8601String(),
                ]
                : null,
            'is_mine' => $isCustomer,
            'is_assigned_to_me' => $isProfessional,
            'has_review' => $hasReview,
            'can_pay' => $isCustomer && $this->isPayable(),
            'can_update_payment' => $isCustomer && $this->status === HireInvoice::STATUS_PAYMENT_SENT,
            'can_confirm' => $isProfessional && $this->status === HireInvoice::STATUS_PAYMENT_SENT,
            'can_dispute' => $isParticipant
                && ! $this->isVoid()
                && ! $this->isPaid(),
            'can_review' => $isCustomer && $this->isPaid() && ! $hasReview,
            'can' => [
                'pay' => $isCustomer && $this->isPayable(),
                'update_payment' => $isCustomer && $this->status === HireInvoice::STATUS_PAYMENT_SENT,
                'confirm' => $isProfessional && $this->status === HireInvoice::STATUS_PAYMENT_SENT,
                'review' => $isCustomer && $this->isPaid() && ! $hasReview,
                'dispute' => $isParticipant && ! $this->isVoid() && ! $this->isPaid(),
            ],
            'customer' => $this->whenLoaded('customer', fn () => $this->customer === null ? null : [
                'id' => $this->customer->id,
                'name' => $this->customer->displayName(),
            ]),
            'professional' => $this->whenLoaded('professional', fn () => $this->professional === null ? null : [
                'id' => $this->professional->id,
                'name' => $this->professional->displayName(),
            ]),
            'request' => $this->whenLoaded('serviceRequest', fn () => $this->serviceRequest === null ? null : [
                'id' => $this->serviceRequest->id,
                'code' => $this->serviceRequest->code,
                'title' => $this->serviceRequest->title,
                'profession' => $this->serviceRequest->profession,
                'profession_label' => $this->serviceRequest->professionDefinition?->name_en,
                'profession_label_mm' => $this->serviceRequest->professionDefinition?->name_mm,
                'profession_icon' => $this->serviceRequest->professionDefinition?->icon,
                'status' => $this->serviceRequest->status,
                'job_type' => $this->serviceRequest->job_type,
                'payment_timing' => $this->serviceRequest->payment_timing,
                'completed_at' => optional($this->serviceRequest->completed_at)->toIso8601String(),
            ]),
            'review' => $this->whenLoaded('review', fn () => $this->review === null ? null : [
                'id' => $this->review->id,
                'rating' => (int) $this->review->rating,
                'comment' => $this->review->comment,
                'tags' => $this->review->tags ?? [],
                'created_at' => optional($this->review->created_at)->toIso8601String(),
            ]),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
