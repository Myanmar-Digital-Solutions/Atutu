<?php

namespace App\Modules\HireMe\Services;

use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\HireMe\Models\HireJobSession;
use App\Modules\HireMe\Models\HireServiceRequest;
use Illuminate\Support\Collection;

class HireRequestProjector
{
    /**
     * Recompute the request status projection from its sessions and invoices.
     * See docs/hireme/02-api-state-machine.md section 3.1.
     */
    public function recompute(HireServiceRequest $serviceRequest): HireServiceRequest
    {
        $serviceRequest->refresh();

        if (in_array($serviceRequest->status, [
            HireServiceRequest::STATUS_CANCELLED,
            HireServiceRequest::STATUS_EXPIRED,
        ], true)) {
            return $serviceRequest;
        }

        $sessions = $serviceRequest->sessions()->get();
        $invoices = $serviceRequest->invoices()->get();

        if ($sessions->isEmpty()) {
            return $serviceRequest;
        }

        $total = $sessions->count();
        $settled = $sessions->where('status', HireJobSession::STATUS_SETTLED)->count();
        $allTerminal = $sessions->every(fn (HireJobSession $session) => $session->isTerminal());

        $status = $this->resolveStatus($sessions, $invoices, $total, $settled, $allTerminal);

        $activeSession = $sessions
            ->filter(fn (HireJobSession $session) => ! $session->isTerminal())
            ->sortBy('sequence')
            ->first();

        $paymentStatus = match (true) {
            $settled > 0 && $settled >= $total => HireServiceRequest::PAYMENT_PAID,
            $settled > 0 => HireServiceRequest::PAYMENT_PARTIAL,
            default => $serviceRequest->payment_status === HireServiceRequest::PAYMENT_REFUNDED
                ? HireServiceRequest::PAYMENT_REFUNDED
                : ($serviceRequest->payment_status === HireServiceRequest::PAYMENT_HELD
                    ? HireServiceRequest::PAYMENT_HELD
                    : HireServiceRequest::PAYMENT_UNPAID),
        };

        $ratingDue = $status === HireServiceRequest::STATUS_COMPLETED
            && $this->hasUnreviewedPaidInvoice($serviceRequest);

        $attributes = [
            'status' => $status,
            'payment_status' => $paymentStatus,
            'sessions_total' => $total,
            'sessions_settled' => $settled,
            'active_session_id' => $activeSession?->id,
            'rating_due' => $ratingDue,
            'last_activity_at' => now(),
        ];

        if ($status === HireServiceRequest::STATUS_COMPLETED && $serviceRequest->completed_at === null) {
            $attributes['completed_at'] = now();
        }

        $serviceRequest->forceFill($attributes)->save();

        return $serviceRequest->refresh();
    }

    /**
     * @param  Collection<int, HireJobSession>  $sessions
     * @param  Collection<int, HireInvoice>  $invoices
     */
    private function resolveStatus(
        $sessions,
        $invoices,
        int $total,
        int $settled,
        bool $allTerminal,
    ): string {
        if ($invoices->contains(fn (HireInvoice $invoice) => $invoice->status === HireInvoice::STATUS_DISPUTED)) {
            return HireServiceRequest::STATUS_DISPUTED;
        }

        if ($invoices->contains(fn (HireInvoice $invoice) => $invoice->status === HireInvoice::STATUS_PAYMENT_SENT)) {
            return HireServiceRequest::STATUS_PAYMENT_PENDING;
        }

        if ($invoices->contains(fn (HireInvoice $invoice) => $invoice->isPayable())) {
            return HireServiceRequest::STATUS_AWAITING_PAYMENT;
        }

        if ($sessions->contains(fn (HireJobSession $session) => $session->status === HireJobSession::STATUS_WORK_COMPLETED)) {
            return HireServiceRequest::STATUS_WORK_COMPLETED;
        }

        if ($allTerminal && $settled > 0) {
            return HireServiceRequest::STATUS_COMPLETED;
        }

        if ($settled >= $total && $settled > 0 && $allTerminal) {
            return HireServiceRequest::STATUS_COMPLETED;
        }

        return HireServiceRequest::STATUS_IN_PROGRESS;
    }

    private function hasUnreviewedPaidInvoice(HireServiceRequest $serviceRequest): bool
    {
        return HireInvoice::query()
            ->where('service_request_id', $serviceRequest->id)
            ->where('status', HireInvoice::STATUS_PAID)
            ->whereDoesntHave('review')
            ->exists();
    }
}
