<?php

namespace App\Modules\HireMe\Services;

use App\Modules\Chat\Events\MessageSent;
use App\Modules\Chat\Models\Message;
use App\Modules\Chat\Services\SpecialMessageService;
use App\Modules\HireMe\Events\HireOfferUpdated;
use App\Modules\HireMe\Events\HireRequestUpdated;
use App\Modules\HireMe\Models\HireBid;
use App\Modules\HireMe\Models\HireJobSession;
use App\Modules\HireMe\Models\HireOffer;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Models\HireRequestEvent;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Shared\Http\Concerns\BroadcastsSafely;
use App\Modules\TripAlerts\Services\TripAlertService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class HireOfferService
{
    use BroadcastsSafely;

    public function __construct(
        private readonly HireConversationService $conversations,
        private readonly SpecialMessageService $messages,
        private readonly HireStatusService $statuses,
        private readonly HireEventLogger $events,
        private readonly NotificationService $notifications,
        private readonly HireReviewService $reviews,
        private readonly TripAlertService $tripAlerts,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{offer: HireOffer, message: Message, superseded_offer_id: ?int}
     */
    public function create(User $actor, HireServiceRequest $serviceRequest, array $attributes): array
    {
        if (! $serviceRequest->isOpen()) {
            abort(409, 'request_locked');
        }

        if ($serviceRequest->accepted_offer_id !== null) {
            abort(409, 'request_locked');
        }

        [$professional, $profile] = $this->resolveProfessional($actor, $serviceRequest, $attributes);
        $customer = $serviceRequest->customer;

        if ($customer === null) {
            abort(404);
        }

        if (! $profile->isApproved()) {
            throw ValidationException::withMessages([
                'professional_id' => ['This professional is not approved yet.'],
            ]);
        }

        if ($profile->isJobsBlocked()) {
            abort(409, 'commission_limit_reached');
        }

        $jobType = (string) ($attributes['job_type'] ?? $serviceRequest->job_type ?? HireServiceRequest::JOB_TYPE_ONE_OFF);

        if (! in_array($jobType, HireServiceRequest::JOB_TYPES, true)) {
            throw ValidationException::withMessages([
                'job_type' => ['Choose one_off, recurring_session or hourly.'],
            ]);
        }

        if ($jobType === HireServiceRequest::JOB_TYPE_RECURRING
            && $serviceRequest->job_type !== null
            && $serviceRequest->job_type !== HireServiceRequest::JOB_TYPE_RECURRING) {
            throw ValidationException::withMessages([
                'job_type' => ['This request was posted for '.str_replace('_', ' ', $serviceRequest->job_type).' work.'],
            ]);
        }

        $price = (int) $attributes['price'];
        $maxBudget = max(1, (int) config('atutu.hire_me.max_budget', 5000000));

        if ($price <= 0 || $price > $maxBudget) {
            throw ValidationException::withMessages([
                'price' => ['The price must be between 1 and '.$maxBudget.'.'],
            ]);
        }

        $sessionsCount = 1;
        $sessionDuration = isset($attributes['session_duration_minutes'])
            ? (int) $attributes['session_duration_minutes']
            : null;
        $estimatedHours = isset($attributes['estimated_hours']) ? (float) $attributes['estimated_hours'] : null;
        $maxHours = isset($attributes['max_hours']) ? (float) $attributes['max_hours'] : null;

        if ($jobType === HireServiceRequest::JOB_TYPE_RECURRING) {
            $sessionsCount = max(1, (int) ($attributes['sessions_count'] ?? 1));
            $maxSessions = max(1, (int) config('atutu.hire_me.max_sessions_per_offer', 52));

            if ($sessionsCount > $maxSessions) {
                throw ValidationException::withMessages([
                    'sessions_count' => ['A single offer can cover at most '.$maxSessions.' sessions.'],
                ]);
            }

            $recurrence = $attributes['recurrence'] ?? null;

            if (! is_array($recurrence) || $recurrence === []) {
                throw ValidationException::withMessages([
                    'recurrence' => ['Recurring offers need a recurrence schedule.'],
                ]);
            }
        }

        if ($jobType === HireServiceRequest::JOB_TYPE_HOURLY) {
            if ($estimatedHours === null || $estimatedHours < 0.25 || $estimatedHours > 24) {
                throw ValidationException::withMessages([
                    'estimated_hours' => ['Estimated hours must be between 0.25 and 24.'],
                ]);
            }

            if ($maxHours !== null && ($maxHours < $estimatedHours || $maxHours > 24)) {
                throw ValidationException::withMessages([
                    'max_hours' => ['The hourly cap must be at least the estimate and at most 24.'],
                ]);
            }
        }

        $maxDuration = max(60, (int) config('atutu.hire_me.max_hours_per_session', 12) * 60);

        if ($sessionDuration !== null && ($sessionDuration < 15 || $sessionDuration > $maxDuration)) {
            throw ValidationException::withMessages([
                'session_duration_minutes' => ['A session must last between 15 and '.$maxDuration.' minutes.'],
            ]);
        }

        $scheduledStart = $this->parseSchedule((string) $attributes['scheduled_start_at'], 'scheduled_start_at');
        $scheduledEnd = isset($attributes['scheduled_end_at'])
            ? $this->parseSchedule((string) $attributes['scheduled_end_at'], 'scheduled_end_at')
            : null;

        if ($scheduledEnd !== null && $scheduledEnd->lte($scheduledStart)) {
            throw ValidationException::withMessages([
                'scheduled_end_at' => ['The end time must be after the start time.'],
            ]);
        }

        if ($sessionDuration === null && $scheduledEnd !== null) {
            $sessionDuration = (int) $scheduledStart->diffInMinutes($scheduledEnd);
        }

        $settlementPlan = (string) ($attributes['settlement_plan'] ?? HireOffer::SETTLEMENT_PER_SESSION);

        if (! in_array($settlementPlan, HireOffer::SETTLEMENT_PLANS, true)) {
            throw ValidationException::withMessages([
                'settlement_plan' => ['Choose per_session or milestone settlement.'],
            ]);
        }

        if ($settlementPlan === HireOffer::SETTLEMENT_MILESTONE
            && ($jobType !== HireServiceRequest::JOB_TYPE_RECURRING
                || (int) ($attributes['milestone_size'] ?? 0) < 1
                || (int) $attributes['milestone_size'] > $sessionsCount)) {
            throw ValidationException::withMessages([
                'milestone_size' => ['A milestone bill needs between 1 and '.$sessionsCount.' sessions.'],
            ]);
        }

        $totalAmount = match ($jobType) {
            HireServiceRequest::JOB_TYPE_RECURRING => $price * $sessionsCount,
            HireServiceRequest::JOB_TYPE_HOURLY => (int) round($price * (float) $estimatedHours),
            default => $price,
        };

        if ($totalAmount <= 0) {
            throw ValidationException::withMessages([
                'price' => ['The offer total must be greater than zero.'],
            ]);
        }

        $ttlMinutes = max(5, (int) ($attributes['expires_in_minutes']
            ?? config('atutu.hire_me.offer_ttl_minutes', 1440)));
        $conversation = $this->conversations->between($customer, $professional);

        if (isset($attributes['conversation_id'])
            && (int) $attributes['conversation_id'] !== $conversation->id) {
            throw ValidationException::withMessages([
                'conversation_id' => ['Use the conversation shared with this professional.'],
            ]);
        }

        if ($serviceRequest->conversation_id === null) {
            $serviceRequest->forceFill(['conversation_id' => $conversation->id])->save();
        }

        $superseded = HireOffer::query()
            ->where('request_id', $serviceRequest->id)
            ->where('created_by', $actor->id)
            ->where('status', HireOffer::STATUS_PENDING)
            ->get();

        $offer = DB::transaction(function () use (
            $actor,
            $serviceRequest,
            $professional,
            $profile,
            $conversation,
            $jobType,
            $price,
            $sessionsCount,
            $sessionDuration,
            $estimatedHours,
            $maxHours,
            $scheduledStart,
            $scheduledEnd,
            $settlementPlan,
            $totalAmount,
            $ttlMinutes,
            $superseded,
            $attributes,
        ): HireOffer {
            foreach ($superseded as $previous) {
                $previous->forceFill(['status' => HireOffer::STATUS_SUPERSEDED])->save();
            }

            $offer = HireOffer::query()->create([
                'request_id' => $serviceRequest->id,
                'conversation_id' => $conversation->id,
                'created_by' => $actor->id,
                'offered_by' => $actor->id === $serviceRequest->customer_id
                    ? HireOffer::OFFERED_BY_CUSTOMER
                    : HireOffer::OFFERED_BY_PROFESSIONAL,
                'professional_id' => $professional->id,
                'hire_profile_id' => $profile->id,
                'job_type' => $jobType,
                'currency' => $serviceRequest->currency,
                'price' => $price,
                'total_amount' => $totalAmount,
                'sessions_count' => $sessionsCount,
                'session_duration_minutes' => $sessionDuration,
                'estimated_hours' => $estimatedHours,
                'max_hours' => $maxHours,
                'recurrence' => $attributes['recurrence'] ?? null,
                'scheduled_start_at' => $scheduledStart,
                'scheduled_end_at' => $scheduledEnd,
                'settlement_plan' => $settlementPlan,
                'milestone_size' => $settlementPlan === HireOffer::SETTLEMENT_MILESTONE
                    ? (int) $attributes['milestone_size']
                    : null,
                'cancellation_hours' => (int) ($attributes['cancellation_hours']
                    ?? config('atutu.hire_me.late_cancel_hours', 24)),
                'terms' => $attributes['terms'] ?? null,
                'status' => HireOffer::STATUS_PENDING,
                'supersedes_offer_id' => $attributes['supersedes_offer_id'] ?? $superseded->first()?->id,
                'expires_at' => now()->addMinutes($ttlMinutes),
            ]);

            $message = $this->messages->create(
                $conversation,
                $actor,
                'hire_offer',
                $this->cardBody($offer),
                $offer,
            );

            $offer->forceFill(['message_id' => $message->id])->save();

            $this->events->record(
                $serviceRequest,
                $actor,
                HireRequestEvent::TYPE_OFFER_CREATED,
                'Offer card sent: '.Money::format($offer->total_amount, $offer->currency).'.',
                ['offer_id' => $offer->id, 'message_id' => $message->id],
            );

            return $offer;
        });

        if ($superseded->isNotEmpty()) {
            $this->notifySuperseded($superseded, $offer);
        }

        $receiverId = $offer->offered_by === HireOffer::OFFERED_BY_CUSTOMER
            ? $offer->professional_id
            : $serviceRequest->customer_id;

        if ($receiverId !== null) {
            $this->notifications->notify(
                (int) $receiverId,
                'hire.offer_received',
                'New HireMe! offer',
                $actor->displayName().' sent an offer for '.$serviceRequest->title.'.',
                [
                    'offer_id' => $offer->id,
                    'request_id' => $serviceRequest->id,
                    'conversation_id' => $conversation->id,
                    'message_id' => $offer->message_id,
                ],
            );
        }

        $this->broadcastSafely(new MessageSent($offer->message()->firstOrFail()));
        $this->broadcastSafely(new HireOfferUpdated($offer->refresh(), 'offer.created'));
        $this->broadcastSafely(new HireRequestUpdated($serviceRequest->refresh(), 'offer.created'));

        return [
            'offer' => $offer->refresh(),
            'message' => $offer->message()->with(['sender', 'reactions', 'replyTo.sender', 'reference'])->firstOrFail(),
            'superseded_offer_id' => $offer->supersedes_offer_id,
        ];
    }

    public function accept(User $actor, HireOffer $offer): HireOffer
    {
        $offer = DB::transaction(function () use ($actor, $offer): HireOffer {
            /** @var HireOffer $locked */
            $locked = HireOffer::query()->whereKey($offer->id)->lockForUpdate()->firstOrFail();

            /** @var HireServiceRequest $serviceRequest */
            $serviceRequest = HireServiceRequest::query()
                ->whereKey($locked->request_id)
                ->lockForUpdate()
                ->firstOrFail();

            $locked->setRelation('request', $serviceRequest);

            if ($locked->receiverId() !== $actor->id) {
                abort(403, 'not_offer_recipient');
            }

            if ((int) $actor->id === (int) $serviceRequest->customer_id) {
                $this->reviews->assertCanStartNewJob($actor, 'accepting a new job');
            }

            if ($serviceRequest->accepted_offer_id !== null || ! $serviceRequest->isOpen()) {
                abort(409, 'request_locked');
            }

            if (! $locked->isPending()) {
                abort(409, 'offer_not_pending');
            }

            if ($locked->isExpired()) {
                abort(410, 'offer_expired');
            }

            $profile = HireProfile::query()->whereKey($locked->hire_profile_id)->first();

            if ($profile === null || ! $profile->isApproved()) {
                throw ValidationException::withMessages([
                    'offer' => ['This professional can no longer take the job.'],
                ]);
            }

            if ($profile->isJobsBlocked()) {
                abort(409, 'commission_limit_reached');
            }

            $professionalId = (int) $locked->professional_id;

            $locked->forceFill([
                'status' => HireOffer::STATUS_ACCEPTED,
                'accepted_at' => now(),
                'accepted_by' => $actor->id,
            ])->save();

            HireOffer::query()
                ->where('request_id', $serviceRequest->id)
                ->whereKeyNot($locked->id)
                ->where('status', HireOffer::STATUS_PENDING)
                ->update([
                    'status' => HireOffer::STATUS_REJECTED,
                    'rejected_at' => now(),
                    'rejection_reason' => 'Another offer was accepted.',
                ]);

            HireBid::query()
                ->where('service_request_id', $serviceRequest->id)
                ->where('professional_id', $professionalId)
                ->where('status', HireBid::STATUS_PENDING)
                ->update([
                    'status' => HireBid::STATUS_ACCEPTED,
                    'responded_at' => now(),
                ]);

            HireBid::query()
                ->where('service_request_id', $serviceRequest->id)
                ->where('professional_id', '!=', $professionalId)
                ->where('status', HireBid::STATUS_PENDING)
                ->update([
                    'status' => HireBid::STATUS_REJECTED,
                    'responded_at' => now(),
                    'rejected_reason' => 'Another offer was accepted.',
                ]);

            $serviceRequest->forceFill([
                'professional_id' => $professionalId,
                'hire_profile_id' => $profile->id,
                'accepted_offer_id' => $locked->id,
                'agreed_amount' => (int) $locked->total_amount,
                'job_type' => $locked->job_type,
                'payment_timing' => HireServiceRequest::PAYMENT_TIMING_POSTPAID,
                'status' => HireServiceRequest::STATUS_IN_PROGRESS,
                'conversation_id' => $locked->conversation_id,
                'agreed_at' => now(),
                'locked_at' => now(),
                'sessions_total' => $locked->sessions_count,
                'sessions_settled' => 0,
                'agreed_terms' => [
                    'offer_id' => $locked->id,
                    'job_type' => $locked->job_type,
                    'price' => (int) $locked->price,
                    'total_amount' => (int) $locked->total_amount,
                    'sessions_count' => (int) $locked->sessions_count,
                    'settlement_plan' => $locked->settlement_plan,
                    'milestone_size' => $locked->milestone_size,
                    'cancellation_hours' => (int) $locked->cancellation_hours,
                    'scheduled_start_at' => optional($locked->scheduled_start_at)->toIso8601String(),
                    'terms' => $locked->terms,
                    'currency' => $locked->currency,
                ],
                'last_activity_at' => now(),
            ])->save();

            $this->generateSessions($serviceRequest, $locked);
            $this->statuses->recompute($serviceRequest);

            $this->events->record(
                $serviceRequest,
                $actor,
                HireRequestEvent::TYPE_OFFER_ACCEPTED,
                'Offer accepted. The job is now in progress.',
                ['offer_id' => $locked->id, 'amount' => (int) $locked->total_amount],
            );

            return $locked->refresh();
        });

        $serviceRequest = $offer->request()->firstOrFail();
        $serviceRequest = $this->statuses->recompute($serviceRequest)->load([
            'customer', 'professional', 'profile.user', 'bids', 'events', 'sessions', 'acceptedOffer',
        ]);

        $this->tripAlerts->trackHireRequest($serviceRequest);

        $counterpartyId = $offer->offered_by === HireOffer::OFFERED_BY_CUSTOMER
            ? $offer->professional_id
            : $serviceRequest->customer_id;

        if ($counterpartyId !== null) {
            $this->notifications->notify(
                (int) $counterpartyId,
                'hire.offer_accepted',
                'HireMe! offer accepted',
                'Your offer for '.$serviceRequest->title.' was accepted.',
                [
                    'offer_id' => $offer->id,
                    'request_id' => $serviceRequest->id,
                    'conversation_id' => $offer->conversation_id,
                ],
            );
        }

        $losingBids = HireBid::query()
            ->where('service_request_id', $serviceRequest->id)
            ->where('status', HireBid::STATUS_REJECTED)
            ->where('rejected_reason', 'Another offer was accepted.')
            ->pluck('professional_id')
            ->unique()
            ->filter(fn ($id) => $id !== null && (int) $id !== (int) $serviceRequest->professional_id);

        if ($losingBids->isNotEmpty()) {
            $this->notifications->notifyMany(
                $losingBids->map(fn ($id) => (int) $id)->all(),
                'hire.offer_rejected',
                'HireMe! request closed',
                $serviceRequest->title.' was assigned to another professional.',
                ['request_id' => $serviceRequest->id],
            );
        }

        $this->broadcastSafely(new HireOfferUpdated($offer->refresh(), 'offer.accepted'));
        $this->broadcastSafely(new HireRequestUpdated($serviceRequest, 'offer.accepted'));

        return $offer->refresh();
    }

    public function reject(User $actor, HireOffer $offer, ?string $reason = null): HireOffer
    {
        $offer->refresh();
        $offer->loadMissing('request');

        if ($offer->receiverId() !== $actor->id) {
            abort(403, 'not_offer_recipient');
        }

        if (! $offer->isPending()) {
            abort(409, 'offer_not_pending');
        }

        $offer->forceFill([
            'status' => HireOffer::STATUS_REJECTED,
            'rejected_at' => now(),
            'rejection_reason' => $reason,
        ])->save();

        $this->events->record(
            $offer->request,
            $actor,
            HireRequestEvent::TYPE_OFFER_REJECTED,
            $reason !== null && $reason !== '' ? 'Offer declined: '.$reason : 'Offer declined.',
            ['offer_id' => $offer->id],
        );

        $this->notifications->notify(
            (int) $offer->created_by,
            'hire.offer_rejected',
            'HireMe! offer declined',
            'Your offer for '.$offer->request->title.' was declined.',
            ['offer_id' => $offer->id, 'request_id' => $offer->request_id],
        );

        $this->broadcastSafely(new HireOfferUpdated($offer->refresh(), 'offer.rejected'));

        return $offer->refresh();
    }

    public function withdraw(User $actor, HireOffer $offer): HireOffer
    {
        $offer->refresh();

        if ($offer->created_by !== $actor->id) {
            abort(403, 'not_offer_recipient');
        }

        if (! $offer->isPending()) {
            abort(409, 'offer_not_pending');
        }

        $offer->forceFill([
            'status' => HireOffer::STATUS_WITHDRAWN,
            'withdrawn_at' => now(),
        ])->save();

        $this->events->record(
            $offer->request,
            $actor,
            HireRequestEvent::TYPE_OFFER_WITHDRAWN,
            'Offer withdrawn.',
            ['offer_id' => $offer->id],
        );

        $this->broadcastSafely(new HireOfferUpdated($offer->refresh(), 'offer.withdrawn'));

        return $offer->refresh();
    }

    private function resolveProfessional(User $actor, HireServiceRequest $serviceRequest, array $attributes): array
    {
        if ($actor->id === $serviceRequest->customer_id) {
            $professionalId = (int) ($attributes['professional_id'] ?? 0);

            if ($professionalId <= 0) {
                throw ValidationException::withMessages([
                    'professional_id' => ['Choose the professional this offer is for.'],
                ]);
            }

            $bid = HireBid::query()
                ->where('service_request_id', $serviceRequest->id)
                ->where('professional_id', $professionalId)
                ->first();

            $profile = HireProfile::query()->where('user_id', $professionalId)->first();

            if ($bid === null || $profile === null) {
                throw ValidationException::withMessages([
                    'professional_id' => ['That professional has not applied to this request.'],
                ]);
            }

            return [User::query()->findOrFail($professionalId), $profile];
        }

        $profile = HireProfile::query()->where('user_id', $actor->id)->first();
        $bid = HireBid::query()
            ->where('service_request_id', $serviceRequest->id)
            ->where('professional_id', $actor->id)
            ->first();

        if ($profile === null || $bid === null) {
            abort(403, 'not_participant');
        }

        if ($serviceRequest->profession !== $profile->profession) {
            throw ValidationException::withMessages([
                'request' => ['This request is for '.$serviceRequest->profession.' professionals.'],
            ]);
        }

        return [$actor, $profile];
    }

    private function parseSchedule(string $value, string $field): CarbonImmutable
    {
        try {
            $at = CarbonImmutable::parse($value);
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                $field => ['Enter a valid date and time.'],
            ]);
        }

        $lead = max(0, (int) config('atutu.hire_me.offer_min_lead_minutes', 30));

        if ($at->lt(now()->addMinutes($lead))) {
            throw ValidationException::withMessages([
                $field => ['Choose a start time at least '.$lead.' minutes from now.'],
            ]);
        }

        if ($at->gt(now()->addDays(180))) {
            throw ValidationException::withMessages([
                $field => ['Choose a start time within the next 180 days.'],
            ]);
        }

        return $at;
    }

    private function generateSessions(HireServiceRequest $serviceRequest, HireOffer $offer): void
    {
        foreach ($this->sessionSlots($offer) as $sequence => $slot) {
            HireJobSession::query()->create([
                'request_id' => $serviceRequest->id,
                'offer_id' => $offer->id,
                'professional_id' => (int) $offer->professional_id,
                'sequence' => $sequence + 1,
                'status' => HireJobSession::STATUS_SCHEDULED,
                'scheduled_start_at' => $slot['start'],
                'scheduled_end_at' => $slot['end'],
                'duration_minutes' => $slot['duration'],
                'amount' => $offer->job_type === HireServiceRequest::JOB_TYPE_HOURLY ? 0 : (int) $offer->price,
                'currency' => $offer->currency,
                'metadata' => ['offer_id' => $offer->id],
            ]);
        }
    }

    /**
     * @return list<array{start: CarbonImmutable, end: ?CarbonImmutable, duration: ?int}>
     */
    private function sessionSlots(HireOffer $offer): array
    {
        $start = CarbonImmutable::parse($offer->scheduled_start_at);
        $duration = $offer->session_duration_minutes;
        $end = $offer->scheduled_end_at !== null ? CarbonImmutable::parse($offer->scheduled_end_at) : null;
        $make = fn (CarbonImmutable $at): array => [
            'start' => $at,
            'end' => $duration !== null ? $at->addMinutes($duration) : null,
            'duration' => $duration,
        ];

        if ($offer->job_type !== HireServiceRequest::JOB_TYPE_RECURRING) {
            return [$make($start)];
        }

        $recurrence = $offer->recurrence ?? [];
        $explicit = $recurrence['sessions'] ?? null;

        if (is_array($explicit) && $explicit !== []) {
            $slots = [];

            foreach (array_slice($explicit, 0, (int) $offer->sessions_count) as $item) {
                if (is_string($item)) {
                    $slots[] = $make(CarbonImmutable::parse($item));

                    continue;
                }

                if (is_array($item) && isset($item['scheduled_start_at'])) {
                    $slotStart = CarbonImmutable::parse($item['scheduled_start_at']);
                    $slotDuration = isset($item['duration_minutes'])
                        ? (int) $item['duration_minutes']
                        : $duration;

                    $slots[] = [
                        'start' => $slotStart,
                        'end' => $slotDuration !== null ? $slotStart->addMinutes($slotDuration) : null,
                        'duration' => $slotDuration,
                    ];
                }
            }

            if ($slots !== []) {
                return $slots;
            }
        }

        $frequency = (string) ($recurrence['frequency'] ?? 'weekly');
        $stepDays = match ($frequency) {
            'daily' => 1,
            'biweekly', 'fortnightly' => 14,
            default => 7,
        };
        $daysOfWeek = array_values(array_filter(array_map(
            fn ($day) => (int) $day,
            (array) ($recurrence['days_of_week'] ?? []),
        )));
        $slots = [];
        $cursor = $start;

        if ($daysOfWeek !== []) {
            $guard = 0;
            $startWeek = $start->copy()->startOfWeek();
            $biweekly = in_array($frequency, ['biweekly', 'fortnightly'], true);

            while (count($slots) < (int) $offer->sessions_count && $guard < 400) {
                $weekMatches = ! $biweekly
                    || intdiv((int) $startWeek->diffInDays($cursor->copy()->startOfWeek()), 7) % 2 === 0;

                if ($weekMatches && in_array($cursor->dayOfWeekIso, $daysOfWeek, true)) {
                    $slots[] = $make($cursor);
                }

                $cursor = $cursor->addDay();
                $guard++;
            }
        } else {
            for ($index = 0; $index < (int) $offer->sessions_count; $index++) {
                $slots[] = $make($start->addDays($stepDays * $index));
            }
        }

        return $slots;
    }

    private function cardBody(HireOffer $offer): string
    {
        $when = optional($offer->scheduled_start_at)->format('D j M, g:i A') ?? '';
        $price = number_format((int) $offer->price);

        return match ($offer->job_type) {
            HireServiceRequest::JOB_TYPE_RECURRING => $price.' '.$offer->currency.' × '
                .$offer->sessions_count.' sessions · starts '.$when,
            HireServiceRequest::JOB_TYPE_HOURLY => $price.' '.$offer->currency.'/hr × '
                .rtrim(rtrim(number_format((float) $offer->estimated_hours, 2), '0'), '.').' h · '.$when,
            default => $price.' '.$offer->currency.' · '.$when,
        };
    }

    /**
     * @param  Collection<int, HireOffer>  $superseded
     */
    private function notifySuperseded(Collection $superseded, HireOffer $replacement): void
    {
        foreach ($superseded as $previous) {
            $this->broadcastSafely(new HireOfferUpdated($previous->refresh(), 'offer.superseded', [
                'replaced_by_offer_id' => $replacement->id,
            ]));
        }
    }
}
