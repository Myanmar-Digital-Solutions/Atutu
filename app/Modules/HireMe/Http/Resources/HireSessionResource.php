<?php

namespace App\Modules\HireMe\Http\Resources;

use App\Modules\HireMe\Models\HireJobSession;
use App\Modules\HireMe\Models\HireServiceRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin HireJobSession
 */
class HireSessionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $serviceRequest = $this->relationLoaded('request') ? $this->request : null;

        if (! $serviceRequest instanceof HireServiceRequest) {
            $serviceRequest = null;
        }

        $isCustomer = $viewer !== null && $serviceRequest?->customer_id === $viewer->id;
        $isProfessional = $viewer !== null && $this->professional_id === $viewer->id;
        $isScheduled = $this->status === HireJobSession::STATUS_SCHEDULED;
        $isInProgress = $this->status === HireJobSession::STATUS_IN_PROGRESS;
        $isWorkCompleted = $this->status === HireJobSession::STATUS_WORK_COMPLETED;
        $invoiced = $this->relationLoaded('invoices') && $this->invoices->isNotEmpty();

        return [
            'id' => $this->id,
            'request_id' => $this->request_id,
            'offer_id' => $this->offer_id,
            'sequence' => (int) $this->sequence,
            'status' => $this->status,
            'scheduled_start_at' => optional($this->scheduled_start_at)->toIso8601String(),
            'scheduled_end_at' => optional($this->scheduled_end_at)->toIso8601String(),
            'duration_minutes' => $this->duration_minutes === null ? null : (int) $this->duration_minutes,
            'started_at' => optional($this->started_at)->toIso8601String(),
            'work_completed_at' => optional($this->work_completed_at)->toIso8601String(),
            'approved_at' => optional($this->approved_at)->toIso8601String(),
            'settled_at' => optional($this->settled_at)->toIso8601String(),
            'cancelled_at' => optional($this->cancelled_at)->toIso8601String(),
            'cancelled_by' => $this->cancelled_by,
            'cancellation_reason' => $this->cancellation_reason,
            'hours_worked' => $this->hours_worked === null ? null : (float) $this->hours_worked,
            'amount' => $this->amount === null ? null : (int) $this->amount,
            'currency' => $this->currency,
            'professional_notes' => $this->professional_notes,
            'evidence' => $this->evidence ?? [],
            'rework_count' => (int) $this->rework_count,
            'rework_reason' => $this->rework_reason,
            'last_rework_at' => optional($this->last_rework_at)->toIso8601String(),
            'is_mine' => $isProfessional,
            'is_customer' => $isCustomer,
            'is_invoiced' => $invoiced,
            'can_start' => $isProfessional && $isScheduled
                && ($this->scheduled_start_at === null
                    || $this->scheduled_start_at->lte(now()->addDay())),
            'can_complete' => $isProfessional
                && in_array($this->status, [
                    HireJobSession::STATUS_IN_PROGRESS,
                    HireJobSession::STATUS_REWORK_REQUESTED,
                ], true),
            'can_approve' => $isCustomer && $isWorkCompleted && ! $invoiced,
            'can_request_rework' => $isCustomer && $isWorkCompleted && ! $invoiced,
            'can_cancel' => ($isCustomer || $isProfessional) && ($isScheduled || $isInProgress) && ! $invoiced,
            'can_reschedule' => ($isCustomer || $isProfessional) && $isScheduled && ! $invoiced,
            'invoices' => $this->whenLoaded('invoices', fn () => $this->invoices
                ->map(fn ($invoice) => [
                    'id' => $invoice->id,
                    'number' => $invoice->number,
                    'status' => $invoice->status,
                    'total' => (int) $invoice->total,
                    'currency' => $invoice->currency,
                ])
                ->values()
                ->all()),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
