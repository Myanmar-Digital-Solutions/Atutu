<?php

namespace App\Modules\HireMe\Http\Resources;

use App\Modules\HireMe\Models\HireBid;
use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\HireMe\Models\HireJobSession;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\Users\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin HireServiceRequest
 */
class HireRequestResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $viewerProfile = $request->attributes->get('hire_viewer_profile');
        $isCustomer = $viewer !== null && $this->customer_id === $viewer->id;
        $isAssigned = $viewer !== null && $this->professional_id === $viewer->id;
        $isParticipant = $isCustomer || $isAssigned;
        // The exact address is only disclosed to the assigned professional or the owner.
        $canSeeLocation = $isParticipant;
        $loadedBids = $this->relationLoaded('bids') ? $this->bids : null;
        $myBid = $loadedBids?->firstWhere('professional_id', $viewer?->id);

        $canBid = $viewer !== null
            && $viewerProfile instanceof HireProfile
            && $viewerProfile->isApproved()
            && $viewerProfile->profession === $this->profession
            && ! $isCustomer
            && $this->isOpen()
            && ($this->bidding_closes_at === null || $this->bidding_closes_at->isFuture())
            && ($myBid === null || $myBid->isPending());

        return [
            'id' => $this->id,
            'code' => $this->code,
            'job_type' => $this->job_type,
            'payment_timing' => $this->payment_timing,
            'is_postpaid' => $this->isPostpaid(),
            'is_escrow' => $this->isEscrow(),
            'is_locked' => $this->isLocked(),
            'posting_fee' => (int) $this->posting_fee,
            'posting_fee_refunded_at' => optional($this->posting_fee_refunded_at)->toIso8601String(),
            'conversation_id' => $this->conversation_id,
            'accepted_offer_id' => $this->accepted_offer_id,
            'sessions_total' => (int) $this->sessions_total,
            'sessions_settled' => (int) $this->sessions_settled,
            'active_session_id' => $this->active_session_id,
            'rating_due' => (bool) $this->rating_due,
            'agreed_at' => optional($this->agreed_at)->toIso8601String(),
            'locked_at' => optional($this->locked_at)->toIso8601String(),
            'expires_at' => optional($this->expires_at)->toIso8601String(),
            'last_activity_at' => optional($this->last_activity_at)->toIso8601String(),
            'agreed_terms' => $isParticipant ? $this->agreed_terms : null,
            'profession' => $this->profession,
            'profession_label' => $this->professionDefinition?->name_en,
            'profession_label_mm' => $this->professionDefinition?->name_mm,
            'profession_icon' => $this->professionDefinition?->icon,
            'profession_group' => $this->professionDefinition?->group,
            'title' => $this->title,
            'description' => $this->description,
            'budget_type' => $this->budget_type,
            'budget_min' => $this->budget_min === null ? null : (int) $this->budget_min,
            'budget_max' => $this->budget_max === null ? null : (int) $this->budget_max,
            'currency' => $this->currency,
            'urgency' => $this->urgency,
            'scheduled_at' => optional($this->scheduled_at)->toIso8601String(),
            'address' => $canSeeLocation ? $this->address : null,
            'area' => $canSeeLocation ? $this->address : $this->approximateArea(),
            'latitude' => $canSeeLocation ? $this->latitude : null,
            'longitude' => $canSeeLocation ? $this->longitude : null,
            'distance_km' => $this->getAttribute('distance_km'),
            'status' => $this->status,
            'payment_status' => $this->payment_status,
            'agreed_amount' => $this->agreed_amount === null ? null : (int) $this->agreed_amount,
            'bidding_closes_at' => optional($this->bidding_closes_at)->toIso8601String(),
            'bids_count' => (int) ($this->bids_count ?? $this->bids?->count() ?? 0),
            'is_mine' => $isCustomer,
            'is_assigned_to_me' => $isAssigned,
            'is_participant' => $isParticipant,
            'can_bid' => $canBid,
            'can_offer' => $viewer !== null
                && $viewerProfile instanceof HireProfile
                && $viewerProfile->isApproved()
                && ! $viewerProfile->isJobsBlocked()
                && ! $isCustomer
                && $this->isOpen()
                && ! $this->isLocked()
                && ($myBid !== null || $loadedBids === null),
            'can_create_offer' => $viewer !== null
                && $this->isOpen()
                && ! $this->isLocked()
                && (
                    ($isCustomer && $this->relationLoaded('bids'))
                    || ($viewerProfile instanceof HireProfile
                        && $viewerProfile->isApproved()
                        && ! $viewerProfile->isJobsBlocked()
                        && $myBid !== null)
                ),
            'next_action' => $this->nextAction($viewer, $isCustomer, $isAssigned),
            'invoice_summary' => $this->invoiceSummary(),
            'active_session' => $this->whenLoaded('activeSession', fn () => $this->activeSession === null
                ? null
                : (new HireSessionResource($this->activeSession))->resolve($request)),
            'offers' => $this->whenLoaded('offers', fn () => $this->offers
                ->map(fn ($offer) => (new HireOfferResource($offer))->resolve($request))
                ->values()
                ->all()),
            'can_cancel' => $isParticipant && ! $this->isTerminal(),
            'has_review' => $this->whenLoaded('review', fn () => $this->review !== null),
            'started_at' => optional($this->started_at)->toIso8601String(),
            'completed_at' => optional($this->completed_at)->toIso8601String(),
            'cancelled_at' => optional($this->cancelled_at)->toIso8601String(),
            'cancelled_by' => $this->cancelled_by,
            'cancellation_reason' => $this->cancellation_reason,
            'customer' => $this->whenLoaded('customer', fn () => $this->customer === null ? null : [
                'id' => $this->customer->id,
                'name' => $this->customer->displayName(),
                'username' => $this->customer->username,
                'avatar_url' => $this->customer->avatar_url,
            ]),
            'professional' => $this->whenLoaded('professional', fn () => $this->professional === null ? null : [
                'id' => $this->professional->id,
                'name' => $this->professional->displayName(),
                'username' => $this->professional->username,
                'avatar_url' => $this->professional->avatar_url,
                'phone' => $this->professional->phone,
            ]),
            'profile' => $this->whenLoaded('profile', fn () => $this->profile === null
                ? null
                : (new HireProfileResource($this->profile))->resolve($request)),
            'team_id' => $this->team_id,
            'team' => $this->whenLoaded('team', fn () => $this->team === null ? null : [
                'id' => $this->team->id,
                'name' => $this->team->name,
                'slug' => $this->team->slug,
                'profession' => $this->team->profession,
                'avatar_url' => $this->team->avatar_url,
            ]),
            'my_bid' => $myBid instanceof HireBid
                ? (new HireBidResource($myBid->loadMissing(['professional', 'profile.user', 'team'])))->resolve($request)
                : null,
            'bids' => $isCustomer && $this->relationLoaded('bids')
                ? $this->bids
                    ->map(fn ($bid) => (new HireBidResource($bid))->resolve($request))
                    ->values()
                    ->all()
                : null,
            'events' => $this->whenLoaded('events', fn () => $this->events
                ->map(fn ($event) => [
                    'id' => $event->id,
                    'type' => $event->type,
                    'message' => $event->message,
                    'latitude' => $event->latitude,
                    'longitude' => $event->longitude,
                    'data' => $event->data,
                    'created_at' => optional($event->created_at)->toIso8601String(),
                ])
                ->values()
                ->all()),
            'invoice' => $this->whenLoaded('invoice', fn () => $this->invoice === null
                ? null
                : (new HireInvoiceResource($this->invoice))->resolve($request)),
            'invoices' => $this->whenLoaded('invoices', fn () => $this->invoices
                ->map(fn ($invoice) => (new HireInvoiceResource($invoice))->resolve($request))
                ->values()
                ->all()),
            'accepted_offer' => $this->whenLoaded('acceptedOffer', fn () => $this->acceptedOffer === null
                ? null
                : (new HireOfferResource($this->acceptedOffer))->resolve($request)),
            'sessions' => $this->whenLoaded('sessions', fn () => $this->sessions
                ->map(fn ($session) => (new HireSessionResource($session))->resolve($request))
                ->values()
                ->all()),
            'review' => $this->whenLoaded('review', fn () => $this->review === null ? null : [
                'id' => $this->review->id,
                'rating' => (int) $this->review->rating,
                'comment' => $this->review->comment,
                'created_at' => optional($this->review->created_at)->toIso8601String(),
            ]),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function nextAction(?User $viewer, bool $isCustomer, bool $isAssigned): ?array
    {
        if ($viewer === null) {
            return null;
        }

        $sessions = $this->relationLoaded('sessions') ? $this->sessions : collect();

        $actionable = $sessions->first(fn ($session) => in_array($session->status, [
            HireJobSession::STATUS_WORK_COMPLETED,
            HireJobSession::STATUS_IN_PROGRESS,
            HireJobSession::STATUS_REWORK_REQUESTED,
            HireJobSession::STATUS_PAYMENT_PENDING,
            HireJobSession::STATUS_SCHEDULED,
        ], true));

        if ($this->isOpen()) {
            if ($isCustomer) {
                return $this->relationLoaded('bids') && $this->bids->isNotEmpty()
                    ? ['actor' => 'customer', 'action' => 'review_applications']
                    : null;
            }

            return ['actor' => 'professional', 'action' => 'apply'];
        }

        $invoice = null;

        if ($this->relationLoaded('invoices')) {
            $invoice = $this->invoices->first(fn ($item) => in_array($item->status, [
                HireInvoice::STATUS_ISSUED,
                HireInvoice::STATUS_OVERDUE,
                HireInvoice::STATUS_PAYMENT_SENT,
            ], true));
        }

        if ($isCustomer && $this->status === HireServiceRequest::STATUS_AWAITING_PAYMENT && $invoice !== null) {
            return ['actor' => 'customer', 'action' => 'pay_invoice', 'invoice_id' => $invoice->id];
        }

        if ($isCustomer && $actionable !== null
            && $actionable->status === HireJobSession::STATUS_WORK_COMPLETED) {
            return ['actor' => 'customer', 'action' => 'approve_session', 'session_id' => $actionable->id];
        }

        if ($isAssigned && $this->status === HireServiceRequest::STATUS_PAYMENT_PENDING && $invoice !== null) {
            return ['actor' => 'professional', 'action' => 'confirm_payment', 'invoice_id' => $invoice->id];
        }

        if ($isAssigned && $actionable !== null) {
            if ($actionable->status === HireJobSession::STATUS_SCHEDULED
                && ($actionable->scheduled_start_at === null
                    || $actionable->scheduled_start_at->lte(now()->addDay()))) {
                return ['actor' => 'professional', 'action' => 'start_session', 'session_id' => $actionable->id];
            }

            if (in_array($actionable->status, [
                HireJobSession::STATUS_IN_PROGRESS,
                HireJobSession::STATUS_REWORK_REQUESTED,
            ], true)) {
                return ['actor' => 'professional', 'action' => 'complete_session', 'session_id' => $actionable->id];
            }
        }

        if ($isCustomer && $this->status === HireServiceRequest::STATUS_COMPLETED && $this->rating_due) {
            $reviewable = $this->relationLoaded('invoices')
                ? $this->invoices
                    ->where('status', HireInvoice::STATUS_PAID)
                    ->first(fn ($item) => $item->review === null)
                : null;

            return array_filter([
                'actor' => 'customer',
                'action' => 'review',
                'invoice_id' => $reviewable?->id,
            ], fn ($value) => $value !== null);
        }

        return null;
    }

    private function approximateArea(): ?string
    {
        $parts = array_values(array_filter(array_map(
            fn ($part) => trim((string) $part),
            explode(',', (string) $this->address),
        )));

        if (count($parts) < 2) {
            return null;
        }

        return $parts[count($parts) - 1];
    }

    /**
     * @return array<string, int>|null
     */
    private function invoiceSummary(): ?array
    {
        if (! $this->relationLoaded('invoices')) {
            return null;
        }

        $paid = $this->invoices->where('status', HireInvoice::STATUS_PAID);

        return [
            'issued' => $this->invoices->whereIn('status', [
                HireInvoice::STATUS_ISSUED,
                HireInvoice::STATUS_OVERDUE,
            ])->count(),
            'paid' => $paid->count(),
            'total_billed' => (int) $this->invoices->sum('total'),
            'total_paid' => (int) $paid->sum('total'),
        ];
    }
}
