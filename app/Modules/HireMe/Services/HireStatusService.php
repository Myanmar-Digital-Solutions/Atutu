<?php

namespace App\Modules\HireMe\Services;

use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\HireMe\Models\HireJobSession;
use App\Modules\HireMe\Models\HireOffer;
use App\Modules\HireMe\Models\HireServiceRequest;
use Illuminate\Support\Collection;

class HireStatusService
{
    public function recompute(HireServiceRequest $request): HireServiceRequest
    {
        $request->refresh();

        if ($request->isTerminal()) {
            return $request;
        }

        $sessions = $request->sessions()->get();
        $invoices = $request->invoices()->get();

        if (! $request->isLocked() && $sessions->isEmpty()) {
            return $request;
        }

        $settled = $sessions->where('status', HireJobSession::STATUS_SETTLED);
        $activeSession = $sessions
            ->whereIn('status', [HireJobSession::STATUS_IN_PROGRESS, HireJobSession::STATUS_REWORK_REQUESTED])
            ->sortByDesc('sequence')
            ->first();

        $status = $this->project($sessions, $invoices);

        if ($status === HireServiceRequest::STATUS_AWAITING_PAYMENT
            && ! $invoices->contains(fn (HireInvoice $invoice) => $invoice->isPayable())
            && $request->acceptedOffer?->settlement_plan === HireOffer::SETTLEMENT_MILESTONE) {
            $status = HireServiceRequest::STATUS_WORK_COMPLETED;
        }

        $request->forceFill($this->attributes($request, $sessions, $settled, $activeSession, $status));

        if ($request->isPostpaid()) {
            $request->payment_status = $this->paymentStatus($sessions, $settled->count());
        }

        $request->save();

        return $request->refresh();
    }

    /**
     * @param  Collection<int, HireJobSession>  $sessions
     * @return array<string, mixed>
     */
    private function attributes(
        HireServiceRequest $request,
        $sessions,
        $settled,
        ?HireJobSession $activeSession,
        string $status,
    ): array {
        $attributes = [
            'status' => $status,
            'sessions_total' => $sessions->count(),
            'sessions_settled' => $settled->count(),
            'active_session_id' => $activeSession?->id,
            'last_activity_at' => now(),
        ];

        if ($status === HireServiceRequest::STATUS_COMPLETED) {
            if ($request->completed_at === null) {
                $attributes['completed_at'] = now();
            }
            $attributes['rating_due'] = $this->hasUnreviewedPaidInvoice($request);
        } else {
            $attributes['rating_due'] = false;
        }

        return $attributes;
    }

    private function hasUnreviewedPaidInvoice(HireServiceRequest $request): bool
    {
        return HireInvoice::query()
            ->where('service_request_id', $request->id)
            ->where('status', HireInvoice::STATUS_PAID)
            ->whereDoesntHave('review')
            ->exists();
    }

    /**
     * @param  Collection<int, HireJobSession>  $sessions
     * @param  Collection<int, HireInvoice>  $invoices
     */
    private function project($sessions, $invoices): string
    {
        if ($invoices->contains('status', HireInvoice::STATUS_DISPUTED)
            || $sessions->contains(fn (HireJobSession $session) => (bool) data_get($session->metadata, 'disputed'))) {
            return HireServiceRequest::STATUS_DISPUTED;
        }

        if ($invoices->contains('status', HireInvoice::STATUS_PAYMENT_SENT)) {
            return HireServiceRequest::STATUS_PAYMENT_PENDING;
        }

        $invoicedSessionIds = $invoices
            ->whereIn('status', [
                HireInvoice::STATUS_ISSUED,
                HireInvoice::STATUS_OVERDUE,
                HireInvoice::STATUS_PAYMENT_SENT,
                HireInvoice::STATUS_PAID,
            ])
            ->flatMap(fn (HireInvoice $invoice) => $invoice->sessions()->pluck('hire_job_sessions.id'))
            ->all();

        $awaitingPayment = $invoices->contains(fn (HireInvoice $invoice) => $invoice->isPayable())
            || $sessions->contains(fn (HireJobSession $session) => $session->status === HireJobSession::STATUS_APPROVED
                && ! in_array($session->id, $invoicedSessionIds, true));

        if ($awaitingPayment) {
            return HireServiceRequest::STATUS_AWAITING_PAYMENT;
        }

        $hasActive = $sessions->contains(fn (HireJobSession $session) => in_array($session->status, [
            HireJobSession::STATUS_IN_PROGRESS,
            HireJobSession::STATUS_REWORK_REQUESTED,
        ], true));

        if (! $hasActive && $sessions->contains('status', HireJobSession::STATUS_WORK_COMPLETED)) {
            return HireServiceRequest::STATUS_WORK_COMPLETED;
        }

        $allTerminal = $sessions->isNotEmpty()
            && $sessions->every(fn (HireJobSession $session) => $session->isTerminal());
        $hasSettled = $sessions->contains('status', HireJobSession::STATUS_SETTLED);

        if ($allTerminal && $hasSettled) {
            return HireServiceRequest::STATUS_COMPLETED;
        }

        return HireServiceRequest::STATUS_IN_PROGRESS;
    }

    /**
     * @param  Collection<int, HireJobSession>  $sessions
     */
    private function paymentStatus($sessions, int $settled): string
    {
        $billable = $sessions->filter(fn (HireJobSession $session) => ! in_array($session->status, [
            HireJobSession::STATUS_CANCELLED,
            HireJobSession::STATUS_MISSED,
        ], true));

        if ($settled === 0) {
            return HireServiceRequest::PAYMENT_UNPAID;
        }

        if ($billable->isNotEmpty() && $settled >= $billable->count()) {
            return HireServiceRequest::PAYMENT_PAID;
        }

        return HireServiceRequest::PAYMENT_PARTIAL;
    }
}
