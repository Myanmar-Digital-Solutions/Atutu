<?php

namespace App\Modules\Trade\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Trade\Models\TradeAuditEvent;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeScreeningResult;
use App\Modules\Trade\Models\TradeVerification;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class VerificationService
{
    public function __construct(
        private readonly TradeAuditService $audit,
        private readonly TradeAccessService $access,
        private readonly NotificationService $notifications,
        private readonly SanctionsService $sanctions,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function submit(User $actor, TradeOrganization $organization, array $attributes): TradeVerification
    {
        $pending = $organization->verifications()->pending()->exists();

        if ($pending) {
            throw ValidationException::withMessages([
                'verification' => ['A verification request is already awaiting review.'],
            ]);
        }

        $level = (string) ($attributes['level'] ?? TradeVerification::LEVEL_BUSINESS);

        if (! in_array($level, TradeVerification::LEVELS, true)) {
            throw ValidationException::withMessages([
                'level' => ['Choose a valid verification level.'],
            ]);
        }

        $verification = DB::transaction(function () use ($actor, $organization, $attributes, $level): TradeVerification {
            $verification = $organization->verifications()->create([
                'level' => $level,
                'status' => TradeVerification::STATUS_PENDING,
                'documents' => $attributes['documents'] ?? null,
                'submitted_by' => $actor->id,
                'submitted_at' => now(),
            ]);

            if (! $organization->isVerified()) {
                $organization->forceFill([
                    'verification_status' => TradeOrganization::VERIFICATION_PENDING,
                ])->save();
            }

            $this->audit->record(
                $verification,
                'verification.submitted',
                $actor,
                (int) $organization->id,
                null,
                TradeVerification::STATUS_PENDING,
                null,
                ['level' => $level],
            );

            return $verification;
        });

        if ((bool) config('atutu.trades.verification.auto_approve', false)) {
            return $this->approve(null, $verification, 'Auto-approved by configuration.');
        }

        $this->notifications->notifyAdmins(
            'trade.verification_pending',
            'Trade verification needs review',
            $organization->name.' submitted a '.$level.' verification request.',
            [
                'trade_verification_id' => $verification->id,
                'trade_organization_id' => $organization->id,
            ],
        );

        return $verification->refresh()->load('organization');
    }

    public function approve(?User $reviewer, TradeVerification $verification, ?string $note = null): TradeVerification
    {
        if ($verification->status !== TradeVerification::STATUS_PENDING) {
            throw ValidationException::withMessages([
                'verification' => ['Only a pending verification can be approved.'],
            ]);
        }

        $organization = $verification->organization()->firstOrFail();
        $months = max(1, (int) config('atutu.trades.verification.valid_months', 12));
        $expiresAt = now()->addMonthsNoOverflow($months);

        $verification = DB::transaction(function () use ($verification, $organization, $reviewer, $note, $expiresAt): TradeVerification {
            $verification->forceFill([
                'status' => TradeVerification::STATUS_APPROVED,
                'reviewed_by' => $reviewer?->id,
                'reviewed_at' => now(),
                'review_note' => $note,
                'expires_at' => $expiresAt,
            ])->save();

            $tier = $organization->kind === TradeOrganization::KIND_GOVERNMENT
                ? TradeOrganization::TIER_GOVERNMENT
                : ($organization->tier === TradeOrganization::TIER_GOLD
                    ? TradeOrganization::TIER_GOLD
                    : TradeOrganization::TIER_VERIFIED);

            $fromStatus = $organization->verification_status;

            $organization->forceFill([
                'verification_status' => TradeOrganization::VERIFICATION_VERIFIED,
                'verified_at' => now(),
                'verification_expires_at' => $expiresAt,
                'tier' => $tier,
            ])->save();

            $this->audit->record(
                $verification,
                'verification.approved',
                $reviewer,
                (int) $organization->id,
                TradeVerification::STATUS_PENDING,
                TradeVerification::STATUS_APPROVED,
                $note,
            );

            $this->audit->record(
                $organization,
                'organization.verified',
                $reviewer,
                (int) $organization->id,
                $fromStatus,
                TradeOrganization::VERIFICATION_VERIFIED,
                $note,
                ['expires_at' => $expiresAt->toIso8601String()],
            );

            return $verification;
        });

        $this->notifications->notifyMany(
            $this->access->activeUserIds($organization),
            'trade.verification_approved',
            'Trade verification approved',
            $organization->name.' is now a verified trade organization.',
            [
                'trade_verification_id' => $verification->id,
                'trade_organization_id' => $organization->id,
            ],
        );

        $screening = $this->sanctions->screenOrganization($reviewer, $organization);

        if ($screening->status === TradeScreeningResult::STATUS_POTENTIAL) {
            $this->notifications->notifyAdmins(
                'trade.sanctions_screening',
                'Trade screening needs review',
                $organization->name.' matched a sanctions list entry while being verified.',
                [
                    'trade_screening_result_id' => $screening->id,
                    'trade_organization_id' => $organization->id,
                ],
            );
        }

        return $verification->refresh()->load(['organization', 'reviewer']);
    }

    public function reject(User $reviewer, TradeVerification $verification, string $reason): TradeVerification
    {
        if ($verification->status !== TradeVerification::STATUS_PENDING) {
            throw ValidationException::withMessages([
                'verification' => ['Only a pending verification can be rejected.'],
            ]);
        }

        $organization = $verification->organization()->firstOrFail();

        $verification = DB::transaction(function () use ($verification, $organization, $reviewer, $reason): TradeVerification {
            $verification->forceFill([
                'status' => TradeVerification::STATUS_REJECTED,
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
                'review_note' => $reason,
            ])->save();

            $approved = $organization->verifications()
                ->where('status', TradeVerification::STATUS_APPROVED)
                ->where(fn ($query) => $query
                    ->whereNull('expires_at')
                    ->orWhere('expires_at', '>=', now()))
                ->latest('id')
                ->first();

            if ($approved !== null) {
                $organization->forceFill([
                    'verification_status' => TradeOrganization::VERIFICATION_VERIFIED,
                    'verified_at' => $approved->reviewed_at ?? $approved->updated_at,
                    'verification_expires_at' => $approved->expires_at,
                ])->save();
            } else {
                $organization->forceFill([
                    'verification_status' => TradeOrganization::VERIFICATION_REJECTED,
                    'verification_expires_at' => null,
                ])->save();
            }

            $this->audit->record(
                $verification,
                'verification.rejected',
                $reviewer,
                (int) $organization->id,
                TradeVerification::STATUS_PENDING,
                TradeVerification::STATUS_REJECTED,
                $reason,
            );

            return $verification;
        });

        $this->notifications->notifyMany(
            $this->access->activeUserIds($organization),
            'trade.verification_rejected',
            'Trade verification rejected',
            'Verification for '.$organization->name.' was rejected: '.$reason,
            [
                'trade_verification_id' => $verification->id,
                'trade_organization_id' => $organization->id,
            ],
        );

        return $verification->refresh()->load(['organization', 'reviewer']);
    }

    /**
     * Run the periodic verification maintenance: remind organizations whose
     * approval is close to lapsing, then downgrade approvals that already did.
     *
     * @return array{reminded: int, expired: int}
     */
    public function sweep(): array
    {
        return [
            'reminded' => $this->remindExpiring(),
            'expired' => $this->expireDue(),
        ];
    }

    public function remindExpiring(): int
    {
        $days = max(1, (int) config('atutu.trades.verification.reminder_days', 30));
        $cooldown = max(1, (int) config('atutu.trades.verification.reminder_cooldown_days', 7));
        $reminded = 0;

        TradeOrganization::query()
            ->where('verification_status', TradeOrganization::VERIFICATION_VERIFIED)
            ->whereNotNull('verification_expires_at')
            ->where('verification_expires_at', '>', now())
            ->where('verification_expires_at', '<=', now()->addDays($days))
            ->chunkById(100, function ($organizations) use ($cooldown, &$reminded): void {
                foreach ($organizations as $organization) {
                    $recentlyReminded = TradeAuditEvent::query()
                        ->where('subject_type', $organization->getMorphClass())
                        ->where('subject_id', $organization->id)
                        ->where('action', 'organization.verification_expiring')
                        ->where('created_at', '>=', now()->subDays($cooldown))
                        ->exists();

                    if ($recentlyReminded) {
                        continue;
                    }

                    $this->audit->record(
                        $organization,
                        'organization.verification_expiring',
                        null,
                        (int) $organization->id,
                        TradeOrganization::VERIFICATION_VERIFIED,
                        TradeOrganization::VERIFICATION_VERIFIED,
                        null,
                        ['expires_at' => $organization->verification_expires_at?->toIso8601String()],
                    );

                    $this->notifications->notifyMany(
                        $this->access->activeUserIds($organization),
                        'trade.verification_expiring',
                        'Trade verification expires soon',
                        $organization->name.' verification expires on '
                            .$organization->verification_expires_at?->format('M j, Y')
                            .'. Submit renewal documents to stay verified.',
                        [
                            'trade_organization_id' => $organization->id,
                            'expires_at' => $organization->verification_expires_at?->toIso8601String(),
                        ],
                    );

                    $reminded++;
                }
            });

        return $reminded;
    }

    public function expireDue(): int
    {
        $expired = 0;

        TradeOrganization::query()
            ->where('verification_status', TradeOrganization::VERIFICATION_VERIFIED)
            ->whereNotNull('verification_expires_at')
            ->where('verification_expires_at', '<=', now())
            ->chunkById(100, function ($organizations) use (&$expired): void {
                foreach ($organizations as $organization) {
                    $expiresAt = $organization->verification_expires_at;

                    DB::transaction(function () use ($organization, $expiresAt): void {
                        $verificationIds = $organization->verifications()
                            ->where('status', TradeVerification::STATUS_APPROVED)
                            ->whereNotNull('expires_at')
                            ->where('expires_at', '<=', now())
                            ->pluck('id')
                            ->all();

                        // A renewal already in the queue stays visible on the
                        // organization instead of being overwritten by "expired".
                        $nextStatus = $organization->verifications()->pending()->exists()
                            ? TradeOrganization::VERIFICATION_PENDING
                            : TradeOrganization::VERIFICATION_EXPIRED;

                        $organization->forceFill([
                            'verification_status' => $nextStatus,
                        ])->save();

                        if ($verificationIds !== []) {
                            TradeVerification::query()->whereKey($verificationIds)->update([
                                'status' => TradeVerification::STATUS_EXPIRED,
                            ]);
                        }

                        $this->audit->record(
                            $organization,
                            'organization.verification_expired',
                            null,
                            (int) $organization->id,
                            TradeOrganization::VERIFICATION_VERIFIED,
                            $nextStatus,
                            'Verification period ended.',
                            ['expires_at' => $expiresAt?->toIso8601String()],
                        );

                        foreach ($organization->verifications()->whereKey($verificationIds)->get() as $verification) {
                            $this->audit->record(
                                $verification,
                                'verification.expired',
                                null,
                                (int) $organization->id,
                                TradeVerification::STATUS_APPROVED,
                                TradeVerification::STATUS_EXPIRED,
                                'Verification period ended.',
                                ['expires_at' => $expiresAt?->toIso8601String()],
                            );
                        }
                    });

                    $this->notifications->notifyMany(
                        $this->access->activeUserIds($organization),
                        'trade.verification_expired',
                        'Trade verification expired',
                        $organization->name.' is no longer verified. Submit renewal documents to restore access.',
                        [
                            'trade_organization_id' => $organization->id,
                            'expires_at' => $expiresAt?->toIso8601String(),
                        ],
                    );

                    $expired++;
                }
            });

        return $expired;
    }
}
