<?php

namespace App\Modules\HireMe\Services;

use App\Modules\HireMe\Events\HireRequestUpdated;
use App\Modules\HireMe\Events\HireSessionUpdated;
use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\HireMe\Models\HireInvoiceSession;
use App\Modules\HireMe\Models\HireJobSession;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Models\HireRequestEvent;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Shared\Http\Concerns\BroadcastsSafely;
use App\Modules\TripAlerts\Models\TripAlert;
use App\Modules\TripAlerts\Services\TripAlertService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class HireSessionService
{
    use BroadcastsSafely;

    public function __construct(
        private readonly HireSettlementService $settlements,
        private readonly HireStatusService $statuses,
        private readonly HireEventLogger $events,
        private readonly NotificationService $notifications,
        private readonly TripAlertService $tripAlerts,
    ) {}

    public function start(User $actor, HireJobSession $session, ?float $latitude, ?float $longitude): HireJobSession
    {
        $this->assertProfessional($actor, $session);

        $session = DB::transaction(function () use ($actor, $session, $latitude, $longitude): HireJobSession {
            $locked = HireJobSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();

            $serviceRequest = HireServiceRequest::query()
                ->whereKey($locked->request_id)
                ->lockForUpdate()
                ->firstOrFail();

            $locked->setRelation('request', $serviceRequest);

            if ($locked->status !== HireJobSession::STATUS_SCHEDULED) {
                abort(409, 'invalid_state');
            }

            $start = CarbonImmutable::parse($locked->scheduled_start_at);

            if (now()->lt($start->subDay())) {
                throw ValidationException::withMessages([
                    'session' => ['You can start this session within 24 hours of its scheduled time.'],
                ]);
            }

            $locked->forceFill([
                'status' => HireJobSession::STATUS_IN_PROGRESS,
                'started_at' => now(),
            ])->save();

            $serviceRequest->forceFill([
                'status' => HireServiceRequest::STATUS_IN_PROGRESS,
                'active_session_id' => $locked->id,
                'last_activity_at' => now(),
            ])->save();

            $this->events->record(
                $serviceRequest,
                $actor,
                HireRequestEvent::TYPE_SESSION_STARTED,
                'Session '.$locked->sequence.' started.',
                ['session_id' => $locked->id],
                $locked,
                $latitude,
                $longitude,
            );

            if ($latitude !== null && $longitude !== null) {
                HireProfile::query()->where('user_id', $actor->id)->update([
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                    'location_updated_at' => now(),
                ]);
            }

            return $locked->refresh();
        });

        $serviceRequest = $session->request;

        $this->notifications->notify(
            (int) $serviceRequest->customer_id,
            'hire.work_started',
            'HireMe! work started',
            'The professional started session '.$session->sequence.' for '.$serviceRequest->title.'.',
            ['service_request_id' => $serviceRequest->id, 'session_id' => $session->id],
        );

        $this->broadcastSafely(new HireSessionUpdated($session->refresh(), 'session.started'));
        $this->broadcastSafely(new HireRequestUpdated($serviceRequest->refresh(), 'session.started'));

        if ($latitude !== null && $longitude !== null) {
            $this->tripAlerts->observeSource(
                TripAlert::SOURCE_HIRE_REQUEST,
                (int) $serviceRequest->id,
                (float) $latitude,
                (float) $longitude,
            );
        }

        return $session->refresh();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function complete(User $actor, HireJobSession $session, array $attributes): HireJobSession
    {
        $this->assertProfessional($actor, $session);

        $serviceRequest = $session->request;
        $offer = $session->offer;
        $hourly = $serviceRequest->job_type === HireServiceRequest::JOB_TYPE_HOURLY;
        $hours = isset($attributes['hours_worked']) ? (float) $attributes['hours_worked'] : null;
        $maxHours = $offer?->max_hours !== null
            ? (float) $offer->max_hours
            : max(1.0, (float) config('atutu.hire_me.max_hours_per_session', 12));

        if ($hourly) {
            if ($hours === null || $hours < 0.25 || $hours > $maxHours) {
                throw ValidationException::withMessages([
                    'hours_worked' => ['Enter between 0.25 and '.$maxHours.' hours.'],
                ]);
            }
        }

        $evidence = $attributes['evidence'] ?? [];
        $maxEvidence = max(1, (int) config('atutu.hire_me.max_evidence_items', 6));

        if (is_array($evidence) && count($evidence) > $maxEvidence) {
            throw ValidationException::withMessages([
                'evidence' => ['Attach at most '.$maxEvidence.' files.'],
            ]);
        }

        $amount = $hourly
            ? (int) round((int) ($offer?->price ?? 0) * (float) $hours)
            : (int) ($session->amount > 0 ? $session->amount : (int) ($offer?->price ?? 0));

        if ($amount <= 0) {
            throw ValidationException::withMessages([
                'session' => ['This work has no billable amount.'],
            ]);
        }

        $session = DB::transaction(function () use ($actor, $session, $attributes, $hours, $evidence, $amount): HireJobSession {
            $locked = HireJobSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();

            $serviceRequest = HireServiceRequest::query()
                ->whereKey($locked->request_id)
                ->lockForUpdate()
                ->firstOrFail();

            $locked->setRelation('request', $serviceRequest);

            if (! in_array($locked->status, [
                HireJobSession::STATUS_IN_PROGRESS,
                HireJobSession::STATUS_REWORK_REQUESTED,
            ], true)) {
                abort(409, 'invalid_state');
            }

            $locked->forceFill([
                'status' => HireJobSession::STATUS_WORK_COMPLETED,
                'work_completed_at' => now(),
                'hours_worked' => $hours,
                'amount' => $amount,
                'professional_notes' => $attributes['notes'] ?? null,
                'evidence' => $evidence === [] ? null : $evidence,
                'rework_reason' => null,
            ])->save();

            $this->events->record(
                $serviceRequest,
                $actor,
                HireRequestEvent::TYPE_SESSION_COMPLETED,
                'Session '.$locked->sequence.' marked complete.',
                [
                    'session_id' => $locked->id,
                    'amount' => $amount,
                    'hours_worked' => $hours,
                ],
                $locked,
            );

            $this->statuses->recompute($serviceRequest);

            return $locked->refresh();
        });

        $serviceRequest = $session->request;

        $billing = $this->settlements->issueForSessions(null, $serviceRequest, [$session->id], true);
        $invoice = $billing['invoice'];

        $serviceRequest->refresh();

        $this->notifications->notify(
            (int) $serviceRequest->customer_id,
            'hire.work_completed',
            'HireMe! work completed',
            $invoice === null
                ? 'Session '.$session->sequence.' for '.$serviceRequest->title.' is complete. It will be invoiced when the current milestone is reached.'
                : 'Session '.$session->sequence.' for '.$serviceRequest->title.' is complete. Invoice '.$invoice->number
                    .' for '.Money::format((int) $invoice->total, $invoice->currency).' is ready for payment.',
            [
                'service_request_id' => $serviceRequest->id,
                'session_id' => $session->id,
                'invoice_id' => $invoice?->id,
                'invoice_pending' => $invoice !== null,
            ],
        );

        $this->broadcastSafely(new HireSessionUpdated($session->refresh(), 'session.completed'));
        $this->broadcastSafely(new HireRequestUpdated($serviceRequest->refresh(), 'session.completed'));

        return $session->refresh();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{session: HireJobSession, invoice: ?HireInvoice, milestone: ?array<string, mixed>}
     */
    public function approve(User $actor, HireJobSession $session, array $attributes): array
    {
        return DB::transaction(function () use ($actor, $session, $attributes): array {
            $locked = HireJobSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();

            $serviceRequest = HireServiceRequest::query()
                ->whereKey($locked->request_id)
                ->lockForUpdate()
                ->first();

            if ($serviceRequest === null || ! $serviceRequest->isOwnedBy($actor)) {
                abort(403);
            }

            $locked->setRelation('request', $serviceRequest);

            if ($locked->status !== HireJobSession::STATUS_WORK_COMPLETED) {
                abort(409, 'invalid_state');
            }

            if (isset($attributes['note'])) {
                $locked->forceFill([
                    'metadata' => [...($locked->metadata ?? []), 'approval_note' => $attributes['note']],
                ])->save();
            }

            $result = $this->settlements->issueForSessions($actor, $serviceRequest, [$locked->id]);

            return [
                'session' => $locked->refresh(),
                'invoice' => $result['invoice'],
                'milestone' => $result['milestone'],
            ];
        });
    }

    public function rework(User $actor, HireJobSession $session, string $reason): HireJobSession
    {
        $session = DB::transaction(function () use ($actor, $session, $reason): HireJobSession {
            $locked = HireJobSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();

            $serviceRequest = HireServiceRequest::query()
                ->whereKey($locked->request_id)
                ->lockForUpdate()
                ->first();

            if ($serviceRequest === null || ! $serviceRequest->isOwnedBy($actor)) {
                abort(403);
            }

            $locked->setRelation('request', $serviceRequest);

            if ($locked->status !== HireJobSession::STATUS_WORK_COMPLETED) {
                abort(409, 'invalid_state');
            }

            if (HireInvoiceSession::query()->where('session_id', $locked->id)->exists()) {
                abort(409, 'invalid_state');
            }

            $locked->forceFill([
                'status' => HireJobSession::STATUS_REWORK_REQUESTED,
                'rework_count' => (int) $locked->rework_count + 1,
                'rework_reason' => $reason,
                'last_rework_at' => now(),
                'work_completed_at' => null,
            ])->save();

            $this->events->record(
                $serviceRequest,
                $actor,
                HireRequestEvent::TYPE_SESSION_REWORK,
                'Customer requested rework: '.$reason,
                ['session_id' => $locked->id, 'rework_count' => (int) $locked->rework_count],
                $locked,
            );

            $this->statuses->recompute($serviceRequest);

            return $locked->refresh();
        });

        $serviceRequest = $session->request;

        $this->notifications->notify(
            (int) $serviceRequest->professional_id,
            'hire.rework_requested',
            'HireMe! rework requested',
            'The customer asked for changes on session '.$session->sequence.': '.$reason,
            ['service_request_id' => $serviceRequest->id, 'session_id' => $session->id],
        );

        $this->broadcastSafely(new HireSessionUpdated($session->refresh(), 'session.rework_requested'));
        $this->broadcastSafely(new HireRequestUpdated($serviceRequest->refresh(), 'session.rework_requested'));

        return $session->refresh();
    }

    public function cancel(User $actor, HireJobSession $session, ?string $reason): HireJobSession
    {
        $serviceRequest = $session->request;

        if ($serviceRequest === null || ! $serviceRequest->isParticipant($actor)) {
            abort(403);
        }

        if (! in_array($session->status, [
            HireJobSession::STATUS_SCHEDULED,
            HireJobSession::STATUS_IN_PROGRESS,
        ], true)) {
            abort(409, 'invalid_state');
        }

        if (HireInvoiceSession::query()->where('session_id', $session->id)->exists()) {
            abort(409, 'invalid_state');
        }

        $offer = $session->offer;
        $windowHours = max(0, (int) ($offer?->cancellation_hours ?? config('atutu.hire_me.late_cancel_hours', 24)));
        $late = $session->scheduled_start_at !== null
            && now()->gt(CarbonImmutable::parse($session->scheduled_start_at)->subHours($windowHours));

        $session->forceFill([
            'status' => HireJobSession::STATUS_CANCELLED,
            'cancelled_at' => now(),
            'cancelled_by' => $actor->id,
            'cancellation_reason' => $reason,
            'metadata' => [
                ...($session->metadata ?? []),
                'late_cancel' => $late,
            ],
        ])->save();

        if ((int) $serviceRequest->professional_id === $actor->id && $serviceRequest->hire_profile_id !== null) {
            HireProfile::query()->whereKey($serviceRequest->hire_profile_id)->increment('cancelled_jobs');
        }

        $this->events->record(
            $serviceRequest,
            $actor,
            HireRequestEvent::TYPE_SESSION_CANCELLED,
            'Session '.$session->sequence.' cancelled'.($late ? ' inside the free window.' : '.'),
            ['session_id' => $session->id, 'late_cancel' => $late, 'reason' => $reason],
            $session,
        );

        $this->statuses->recompute($serviceRequest);

        $counterpartyId = $actor->id === $serviceRequest->customer_id
            ? (int) $serviceRequest->professional_id
            : (int) $serviceRequest->customer_id;

        $this->notifications->notify(
            $counterpartyId,
            'hire.session_cancelled',
            'HireMe! session cancelled',
            'Session '.$session->sequence.' for '.$serviceRequest->title.' was cancelled.',
            ['service_request_id' => $serviceRequest->id, 'session_id' => $session->id, 'late_cancel' => $late],
        );

        $this->broadcastSafely(new HireSessionUpdated($session->refresh(), 'session.cancelled', [
            'late_cancel' => $late,
        ]));
        $this->broadcastSafely(new HireRequestUpdated($serviceRequest->refresh(), 'session.cancelled'));

        return $session->refresh();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function reschedule(User $actor, HireJobSession $session, array $attributes): HireJobSession
    {
        $serviceRequest = $session->request;

        if ($serviceRequest === null || ! $serviceRequest->isParticipant($actor)) {
            abort(403);
        }

        if ($session->status !== HireJobSession::STATUS_SCHEDULED) {
            abort(409, 'invalid_state');
        }

        $changes = (array) data_get($session->metadata, 'schedule_changes', []);
        $maxChanges = max(1, (int) config('atutu.hire_me.max_schedule_changes', 3));

        if (count($changes) >= $maxChanges) {
            throw ValidationException::withMessages([
                'scheduled_start_at' => ['This session has reached its reschedule limit.'],
            ]);
        }

        $start = CarbonImmutable::parse((string) $attributes['scheduled_start_at']);

        if ($start->isPast()) {
            throw ValidationException::withMessages([
                'scheduled_start_at' => ['Choose a future time.'],
            ]);
        }

        $changes[] = [
            'from' => optional($session->scheduled_start_at)->toIso8601String(),
            'to' => $start->toIso8601String(),
            'reason' => $attributes['reason'] ?? null,
            'by' => $actor->id,
            'at' => now()->toIso8601String(),
        ];

        $session->forceFill([
            'scheduled_start_at' => $start,
            'scheduled_end_at' => $session->duration_minutes !== null
                ? $start->addMinutes((int) $session->duration_minutes)
                : null,
            'metadata' => [...($session->metadata ?? []), 'schedule_changes' => $changes],
        ])->save();

        $this->events->record(
            $serviceRequest,
            $actor,
            HireRequestEvent::TYPE_SESSION_RESCHEDULED,
            'Session '.$session->sequence.' rescheduled.',
            ['session_id' => $session->id, 'scheduled_start_at' => $start->toIso8601String()],
            $session,
        );

        $counterpartyId = $actor->id === $serviceRequest->customer_id
            ? (int) $serviceRequest->professional_id
            : (int) $serviceRequest->customer_id;

        $this->notifications->notify(
            $counterpartyId,
            'hire.session_rescheduled',
            'HireMe! session rescheduled',
            'Session '.$session->sequence.' was moved to '.$start->format('D j M, g:i A').'.',
            ['service_request_id' => $serviceRequest->id, 'session_id' => $session->id],
        );

        $this->broadcastSafely(new HireSessionUpdated($session->refresh(), 'session.rescheduled'));

        return $session->refresh();
    }

    private function assertProfessional(User $actor, HireJobSession $session): void
    {
        $serviceRequest = $session->request;

        if ($serviceRequest === null || ! $serviceRequest->isAssignedTo($actor)) {
            abort(403, 'not_participant');
        }
    }
}
