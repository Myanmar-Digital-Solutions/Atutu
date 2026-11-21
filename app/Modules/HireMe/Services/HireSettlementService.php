<?php

namespace App\Modules\HireMe\Services;

use App\Modules\HireMe\Events\HireInvoiceUpdated;
use App\Modules\HireMe\Events\HireRequestUpdated;
use App\Modules\HireMe\Events\HireSessionUpdated;
use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\HireMe\Models\HireInvoiceSession;
use App\Modules\HireMe\Models\HireJobSession;
use App\Modules\HireMe\Models\HireOffer;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Models\HireRequestEvent;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\Jobs\Services\TeamEconomyService;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Memberships\Services\LoyaltyService;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Payments\Models\Payment;
use App\Modules\Shared\Http\Concerns\BroadcastsSafely;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class HireSettlementService
{
    use BroadcastsSafely;

    public function __construct(
        private readonly WalletService $wallets,
        private readonly HireStatusService $statuses,
        private readonly HireEventLogger $events,
        private readonly NotificationService $notifications,
        private readonly LoyaltyService $loyalty,
        private readonly TeamEconomyService $teamEconomy,
    ) {}

    /**
     * @param  list<int>  $sessionIds
     * @return array{invoice: ?HireInvoice, sessions: Collection<int, HireJobSession>, milestone: ?array<string, mixed>}
     */
    public function issueForSessions(
        ?User $actor,
        HireServiceRequest $serviceRequest,
        array $sessionIds,
        bool $system = false,
    ): array {
        $result = DB::transaction(function () use ($actor, $serviceRequest, $sessionIds, $system): array {
            /** @var HireServiceRequest $locked */
            $locked = HireServiceRequest::query()
                ->whereKey($serviceRequest->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $system && ($actor === null || ! $locked->isOwnedBy($actor))) {
                abort(403);
            }

            if ($locked->accepted_offer_id === null || $locked->professional_id === null) {
                throw ValidationException::withMessages([
                    'request' => ['This job has no accepted offer yet.'],
                ]);
            }

            $sessions = HireJobSession::query()
                ->where('request_id', $locked->id)
                ->whereIn('id', $sessionIds)
                ->lockForUpdate()
                ->get();

            if ($sessions->count() !== count(array_unique($sessionIds))) {
                abort(404);
            }

            foreach ($sessions as $session) {
                if ($session->status !== HireJobSession::STATUS_WORK_COMPLETED) {
                    throw ValidationException::withMessages([
                        'session' => ['Only work that is marked complete can be approved.'],
                    ]);
                }

                if (HireInvoiceSession::query()->where('session_id', $session->id)->exists()) {
                    throw ValidationException::withMessages([
                        'session' => ['Session '.$session->sequence.' was already billed.'],
                    ]);
                }
            }

            foreach ($sessions as $session) {
                $session->forceFill([
                    'status' => HireJobSession::STATUS_APPROVED,
                    'approved_at' => now(),
                ])->save();

                $this->events->record(
                    $locked,
                    $system ? null : $actor,
                    HireRequestEvent::TYPE_SESSION_APPROVED,
                    $system
                        ? 'Session '.$session->sequence.' approved automatically.'
                        : 'Customer approved session '.$session->sequence.'.',
                    [
                        'session_id' => $session->id,
                        'amount' => (int) $session->amount,
                        'auto' => $system,
                    ],
                    $session,
                );
            }

            $milestone = null;
            $toBill = $sessions;

            if ($locked->accepted_offer_id !== null
                && ($locked->acceptedOffer?->settlement_plan === HireOffer::SETTLEMENT_MILESTONE)) {
                $milestoneSize = max(1, (int) ($locked->acceptedOffer?->milestone_size ?? 1));
                $approvedUnbilled = HireJobSession::query()
                    ->where('request_id', $locked->id)
                    ->where('status', HireJobSession::STATUS_APPROVED)
                    ->whereNotIn('id', HireInvoiceSession::query()->select('session_id'))
                    ->orderBy('sequence')
                    ->get();

                $milestone = [
                    'size' => $milestoneSize,
                    'approved' => $approvedUnbilled->count(),
                    'complete' => $approvedUnbilled->count() >= $milestoneSize,
                ];

                if (! $milestone['complete']) {
                    $this->statuses->recompute($locked);

                    return ['invoice' => null, 'sessions' => $sessions, 'milestone' => $milestone];
                }

                $toBill = $approvedUnbilled->take($milestoneSize);
                $milestone['billed_session_ids'] = $toBill->pluck('id')->all();
            }

            $invoice = $this->createInvoice($locked, $toBill);

            foreach ($toBill as $session) {
                $session->forceFill(['status' => HireJobSession::STATUS_PAYMENT_PENDING])->save();
            }

            $this->statuses->recompute($locked);

            return ['invoice' => $invoice, 'sessions' => $sessions, 'milestone' => $milestone];
        });

        $serviceRequest->refresh();

        if ($result['invoice'] !== null) {
            /** @var HireInvoice $invoice */
            $invoice = $result['invoice'];
            $invoice->load('sessions');
            $serviceRequest = $this->statuses->recompute($serviceRequest);

            $this->notifications->notify(
                (int) $serviceRequest->customer_id,
                'hire.invoice_issued',
                'HireMe! invoice ready',
                'Invoice '.$invoice->number.' for '.Money::format((int) $invoice->total, $invoice->currency).' is ready.',
                [
                    'service_request_id' => $serviceRequest->id,
                    'invoice_id' => $invoice->id,
                ],
            );

            $this->broadcastSafely(new HireInvoiceUpdated($invoice, 'invoice.issued'));
            $this->broadcastSafely(new HireRequestUpdated($serviceRequest, 'invoice.issued', [
                'invoice_id' => $invoice->id,
            ]));
        }

        foreach ($result['sessions'] as $session) {
            $this->broadcastSafely(new HireSessionUpdated($session->refresh(), 'session.approved'));
        }

        return $result;
    }

    /**
     * @param  Collection<int, HireJobSession>  $sessions
     */
    private function createInvoice(HireServiceRequest $serviceRequest, Collection $sessions): HireInvoice
    {
        $subtotal = (int) $sessions->sum(fn (HireJobSession $session) => (int) $session->amount);

        if ($subtotal <= 0) {
            throw ValidationException::withMessages([
                'session' => ['This work has no billable amount yet.'],
            ]);
        }

        $profile = HireProfile::query()->whereKey($serviceRequest->hire_profile_id)->first();
        $commissionBps = $profile?->effectiveCommissionBps()
            ?? (int) config('atutu.hire_me.commission_bps', 1000);
        $commission = (int) round($subtotal * $commissionBps / 10000);
        $payout = $subtotal - $commission;
        $sequence = ((int) HireInvoice::query()
            ->where('service_request_id', $serviceRequest->id)
            ->max('sequence')) + 1;
        $offer = $serviceRequest->acceptedOffer;

        $items = $sessions->map(fn (HireJobSession $session) => [
            'session_id' => $session->id,
            'description' => $this->sessionDescription($serviceRequest, $session),
            'quantity' => 1,
            'unit_amount' => (int) $session->amount,
            'amount' => (int) $session->amount,
        ])->values()->all();

        $invoice = HireInvoice::query()->create([
            'number' => 'HINV-'.str_pad((string) $serviceRequest->id, 6, '0', STR_PAD_LEFT)
                .'-'.str_pad((string) $sequence, 2, '0', STR_PAD_LEFT),
            'service_request_id' => $serviceRequest->id,
            'team_id' => $serviceRequest->team_id,
            'sequence' => $sequence,
            'customer_id' => $serviceRequest->customer_id,
            'professional_id' => (int) $serviceRequest->professional_id,
            'job_type' => $serviceRequest->job_type,
            'settlement_plan' => $offer?->settlement_plan ?? HireOffer::SETTLEMENT_PER_SESSION,
            'currency' => $serviceRequest->currency,
            'items' => $items,
            'subtotal' => $subtotal,
            'platform_fee' => $commission,
            'total' => $subtotal,
            'professional_payout' => $payout,
            'commission_bps' => $commissionBps,
            'commission_status' => HireInvoice::COMMISSION_PENDING,
            'period_start' => $sessions->min('scheduled_start_at'),
            'period_end' => $sessions->max('scheduled_start_at'),
            'due_at' => now()->addDays(max(1, (int) config('atutu.hire_me.invoice_due_days', 7))),
            'status' => HireInvoice::STATUS_ISSUED,
            'issued_at' => now(),
            'metadata' => [
                'service_request_code' => $serviceRequest->code,
                'profession' => $serviceRequest->profession,
            ],
        ]);

        foreach ($sessions as $session) {
            HireInvoiceSession::query()->create([
                'invoice_id' => $invoice->id,
                'session_id' => $session->id,
                'amount' => (int) $session->amount,
                'created_at' => now(),
            ]);
        }

        $this->events->record(
            $serviceRequest,
            $serviceRequest->customer,
            HireRequestEvent::TYPE_INVOICE_ISSUED,
            'Invoice '.$invoice->number.' issued.',
            ['invoice_id' => $invoice->id, 'number' => $invoice->number, 'total' => $subtotal],
        );

        return $invoice;
    }

    private function sessionDescription(HireServiceRequest $serviceRequest, HireJobSession $session): string
    {
        $title = $serviceRequest->title;

        if ($serviceRequest->job_type === HireServiceRequest::JOB_TYPE_RECURRING) {
            return $title.' · session '.$session->sequence.' of '.$serviceRequest->sessions_total;
        }

        return $title;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{invoice: HireInvoice, payment: Payment, wallet: array{balance: int, currency: string}|null}
     */
    public function markPaymentSent(User $actor, HireInvoice $invoice, array $attributes): array
    {
        $result = DB::transaction(function () use ($actor, $invoice, $attributes): array {
            /** @var HireInvoice $locked */
            $locked = HireInvoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($locked->customer_id !== $actor->id) {
                abort(403);
            }

            if ($locked->status === HireInvoice::STATUS_PAYMENT_SENT && $locked->payment_id !== null) {
                return ['invoice' => $locked, 'payment' => $locked->payment()->firstOrFail(), 'wallet' => null];
            }

            if (! $locked->isPayable()) {
                abort(409, 'invalid_state');
            }

            $channel = (string) $attributes['channel'];
            $channels = (array) config('atutu.hire_me.payment_channels', ['cash', 'kpay', 'wave_money', 'wallet']);

            if (! in_array($channel, $channels, true)) {
                throw ValidationException::withMessages([
                    'channel' => ['Choose a supported payment channel.'],
                ]);
            }

            $reference = isset($attributes['channel_reference']) ? trim((string) $attributes['channel_reference']) : null;

            if (in_array($channel, ['kpay', 'wave_money'], true) && ($reference === null || $reference === '')) {
                throw ValidationException::withMessages([
                    'channel_reference' => ['Add the transfer reference for this channel.'],
                ]);
            }

            $payment = null;
            $walletSummary = null;

            if ($channel === 'wallet') {
                $this->wallets->debit(
                    $actor,
                    (int) $locked->total,
                    WalletTransaction::REASON_HIRE_FARE,
                    $locked,
                    'HireMe! payment: '.$locked->number,
                    [
                        'purpose' => 'hire_me_invoice',
                        'invoice_id' => $locked->id,
                        'service_request_id' => $locked->service_request_id,
                    ],
                );

                $payment = Payment::query()->create([
                    'user_id' => $actor->id,
                    'gateway' => 'wallet',
                    'gateway_reference' => 'wallet_'.strtoupper(bin2hex(random_bytes(10))),
                    'amount' => (int) $locked->total,
                    'currency' => $locked->currency,
                    'status' => Payment::STATUS_PENDING,
                    'description' => 'HireMe! invoice '.$locked->number,
                    'subject_type' => $locked->getMorphClass(),
                    'subject_id' => $locked->id,
                    'metadata' => [
                        'purpose' => 'hire_me_invoice',
                        'invoice_id' => $locked->id,
                        'wallet_debited' => true,
                        'note' => $attributes['note'] ?? null,
                    ],
                    'reported_at' => now(),
                ]);

                $walletSummary = $this->wallets->summary($actor);
            } else {
                $payment = Payment::query()->create([
                    'user_id' => $actor->id,
                    'gateway' => $channel,
                    'receipt_path' => $attributes['receipt_path'] ?? null,
                    'channel_reference' => $reference,
                    'amount' => (int) $locked->total,
                    'currency' => $locked->currency,
                    'status' => Payment::STATUS_PENDING,
                    'description' => 'HireMe! invoice '.$locked->number,
                    'subject_type' => $locked->getMorphClass(),
                    'subject_id' => $locked->id,
                    'metadata' => [
                        'purpose' => 'hire_me_invoice',
                        'invoice_id' => $locked->id,
                        'note' => $attributes['note'] ?? null,
                    ],
                    'reported_at' => now(),
                ]);
            }

            $locked->forceFill([
                'status' => HireInvoice::STATUS_PAYMENT_SENT,
                'payment_id' => $payment->id,
                'payment_channel' => $channel,
                'customer_sent_at' => now(),
            ])->save();

            HireJobSession::query()
                ->whereIn('id', $locked->sessions()->pluck('hire_job_sessions.id'))
                ->where('status', HireJobSession::STATUS_APPROVED)
                ->update(['status' => HireJobSession::STATUS_PAYMENT_PENDING]);

            $serviceRequest = $locked->serviceRequest;

            if ($serviceRequest !== null) {
                $this->events->record(
                    $serviceRequest,
                    $actor,
                    HireRequestEvent::TYPE_INVOICE_PAYMENT_SENT,
                    'Customer marked invoice '.$locked->number.' as paid via '.str_replace('_', ' ', $channel).'.',
                    ['invoice_id' => $locked->id, 'channel' => $channel, 'amount' => (int) $locked->total],
                );

                $this->statuses->recompute($serviceRequest);
            }

            return ['invoice' => $locked, 'payment' => $payment, 'wallet' => $walletSummary];
        });

        $invoice = $result['invoice']->refresh();
        $payment = $result['payment']->refresh();

        $this->notifications->notify(
            (int) $invoice->professional_id,
            'hire.payment_sent',
            'HireMe! payment sent',
            'The customer marked invoice '.$invoice->number.' as paid via '.str_replace('_', ' ', (string) $invoice->payment_channel).'. Confirm once received.',
            [
                'service_request_id' => $invoice->service_request_id,
                'invoice_id' => $invoice->id,
            ],
        );

        $this->broadcastSafely(new HireInvoiceUpdated($invoice, 'invoice.payment_sent'));

        if ($invoice->serviceRequest !== null) {
            $this->broadcastSafely(new HireRequestUpdated($invoice->serviceRequest->refresh(), 'invoice.payment_sent', [
                'invoice_id' => $invoice->id,
            ]));
        }

        return [
            'invoice' => $invoice,
            'payment' => $payment->loadMissing('subject'),
            'wallet' => $result['wallet'],
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updatePayment(User $actor, HireInvoice $invoice, array $attributes): array
    {
        return DB::transaction(function () use ($actor, $invoice, $attributes): array {
            /** @var HireInvoice $locked */
            $locked = HireInvoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($locked->customer_id !== $actor->id) {
                abort(403);
            }

            if ($locked->status !== HireInvoice::STATUS_PAYMENT_SENT) {
                abort(409, 'invalid_state');
            }

            $payment = $locked->payment()->lockForUpdate()->first();

            if ($payment === null) {
                abort(409, 'invalid_state');
            }

            $metadata = $payment->metadata ?? [];

            if (array_key_exists('note', $attributes)) {
                $metadata['note'] = $attributes['note'];
            }

            $payment->forceFill([
                'channel_reference' => $attributes['channel_reference'] ?? $payment->channel_reference,
                'receipt_path' => $attributes['receipt_path'] ?? $payment->receipt_path,
                'metadata' => $metadata === [] ? null : $metadata,
            ])->save();

            if (isset($attributes['channel'])) {
                $locked->forceFill(['payment_channel' => (string) $attributes['channel']])->save();
            }

            return ['invoice' => $locked->refresh(), 'payment' => $payment->refresh()];
        });
    }

    /**
     * @return array{invoice: HireInvoice, settlement: array<string, mixed>, request: ?HireServiceRequest}
     */
    public function confirmReceived(User $actor, HireInvoice $invoice): array
    {
        return $this->settleInvoice($actor, $invoice, false);
    }

    /**
     * Support settlement. Records an offline receipt or releases a disputed
     * invoice through the same ledger and commission path used by a
     * professional confirmation, so there is no money shortcut.
     *
     * @return array{invoice: HireInvoice, settlement: array<string, mixed>, request: ?HireServiceRequest}
     */
    public function adminSettle(User $actor, HireInvoice $invoice): array
    {
        if (! $actor->isAdmin()) {
            abort(403);
        }

        return $this->settleInvoice($actor, $invoice, true);
    }

    /**
     * Settle an invoice captured by a hosted provider callback. The capture is
     * posted into HireMe clearing first, then the normal payout and commission
     * legs run, so the callback cannot create money.
     *
     * @return array{invoice: HireInvoice, settlement: array<string, mixed>, request: ?HireServiceRequest}
     */
    public function settleFromGateway(Payment $payment): array
    {
        $invoice = $payment->subject;

        if (! $invoice instanceof HireInvoice) {
            throw new \RuntimeException('The payment is not linked to a HireMe invoice.');
        }

        if ($invoice->status === HireInvoice::STATUS_PAID) {
            return [
                'invoice' => $invoice,
                'settlement' => (array) data_get($invoice->metadata, 'settlement', []),
                'request' => $invoice->serviceRequest,
            ];
        }

        if ((int) $invoice->payment_id !== (int) $payment->id) {
            $invoice->forceFill([
                'payment_id' => $payment->id,
                'payment_channel' => $invoice->payment_channel ?? $payment->gateway,
            ])->save();
        }

        $this->wallets->recordGatewayCapture(
            (string) $payment->gateway,
            WalletService::ACCOUNT_HIRE_CLEARING,
            (int) $invoice->total,
            $invoice,
            'HireMe! provider capture: '.$invoice->number,
            ['invoice_id' => $invoice->id, 'payment_id' => $payment->id],
        );

        $professional = User::query()->findOrFail((int) $invoice->professional_id);

        $result = $this->settleInvoice($professional, $invoice, false, true);

        return [
            'invoice' => $result['invoice'],
            'settlement' => $result['settlement'],
            'request' => $result['request'],
            'invoice_id' => $invoice->id,
            'commission' => (int) ($result['settlement']['commission'] ?? 0),
            'professional_payout' => (int) ($result['settlement']['professional_payout'] ?? 0),
        ];
    }

    public function adminRefund(User $actor, HireInvoice $invoice, string $reason): HireInvoice
    {
        if (! $actor->isAdmin()) {
            abort(403);
        }

        $reason = trim($reason);

        $result = DB::transaction(function () use ($actor, $invoice, $reason): array {
            /** @var HireInvoice $locked */
            $locked = HireInvoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $payment = $locked->payment()->lockForUpdate()->first();

            if ($locked->status === HireInvoice::STATUS_VOID) {
                abort(409, 'invoice_already_void');
            }

            if ($locked->status === HireInvoice::STATUS_PAID
                || ($payment !== null && $payment->status === Payment::STATUS_SUCCEEDED)) {
                throw ValidationException::withMessages([
                    'invoice' => ['Settled invoices cannot be refunded here. Reverse the payout from the wallet ledger first.'],
                ]);
            }

            $refunded = $payment === null ? 0 : $this->refundWalletCapture($locked, $payment, $actor);

            $sessionIds = $locked->sessions()->pluck('hire_job_sessions.id')->all();
            HireInvoiceSession::query()->where('invoice_id', $locked->id)->delete();

            HireJobSession::query()
                ->whereIn('id', $sessionIds)
                ->whereNotIn('status', HireJobSession::TERMINAL_STATUSES)
                ->update([
                    'status' => HireJobSession::STATUS_CANCELLED,
                    'cancelled_at' => now(),
                    'cancelled_by' => $actor->id,
                    'cancellation_reason' => mb_substr('Refunded by support: '.$reason, 0, 191),
                ]);

            $locked->forceFill([
                'status' => HireInvoice::STATUS_VOID,
                'voided_at' => now(),
                'void_reason' => mb_substr('Refunded: '.$reason, 0, 191),
                'disputed_at' => null,
                'metadata' => [
                    ...($locked->metadata ?? []),
                    'resolution' => [
                        'type' => 'refund',
                        'note' => $reason,
                        'by' => $actor->id,
                        'at' => now()->toIso8601String(),
                        'refunded_amount' => $refunded,
                    ],
                ],
            ])->save();

            $serviceRequest = $locked->serviceRequest;

            if ($serviceRequest !== null) {
                $this->events->record(
                    $serviceRequest,
                    $actor,
                    HireRequestEvent::TYPE_INVOICE_REFUNDED,
                    'Support refunded invoice '.$locked->number.': '.$reason,
                    ['invoice_id' => $locked->id, 'amount' => (int) $locked->total, 'wallet_refund' => $refunded],
                );

                $this->cancelRequestIfFinished($serviceRequest, $reason);
            }

            return ['invoice' => $locked, 'request' => $serviceRequest, 'refunded' => $refunded];
        });

        $invoice = $result['invoice']->refresh()->load('sessions');
        $refundBody = 'Invoice '.$invoice->number.' was refunded by support.'
            .($result['refunded'] > 0
                ? ' '.Money::format($result['refunded'], $invoice->currency).' was credited to the customer wallet.'
                : ' No wallet capture needed to be reversed.');

        $this->notifications->notify(
            (int) $invoice->customer_id,
            'hire.invoice_refunded',
            'HireMe! invoice refunded',
            $refundBody,
            ['service_request_id' => $invoice->service_request_id, 'invoice_id' => $invoice->id],
        );

        $this->notifications->notify(
            (int) $invoice->professional_id,
            'hire.invoice_refunded',
            'HireMe! invoice refunded',
            'Invoice '.$invoice->number.' was refunded by support. The related sessions were cancelled.',
            ['service_request_id' => $invoice->service_request_id, 'invoice_id' => $invoice->id],
        );

        $this->broadcastSafely(new HireInvoiceUpdated($invoice, 'invoice.refunded'));

        if ($result['request'] !== null) {
            $this->broadcastSafely(new HireRequestUpdated($result['request']->refresh(), 'invoice.refunded', [
                'invoice_id' => $invoice->id,
            ]));
        }

        return $invoice;
    }

    public function adminRework(User $actor, HireInvoice $invoice, string $reason): HireInvoice
    {
        if (! $actor->isAdmin()) {
            abort(403);
        }

        $reason = trim($reason);

        $result = DB::transaction(function () use ($actor, $invoice, $reason): array {
            /** @var HireInvoice $locked */
            $locked = HireInvoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $payment = $locked->payment()->lockForUpdate()->first();

            if ($locked->status === HireInvoice::STATUS_VOID) {
                abort(409, 'invoice_already_void');
            }

            if ($locked->status === HireInvoice::STATUS_PAID
                || ($payment !== null && $payment->status === Payment::STATUS_SUCCEEDED)) {
                throw ValidationException::withMessages([
                    'invoice' => ['Settled invoices cannot be reopened for rework.'],
                ]);
            }

            $refunded = $payment === null ? 0 : $this->refundWalletCapture($locked, $payment, $actor);

            $sessionIds = $locked->sessions()->pluck('hire_job_sessions.id')->all();
            HireInvoiceSession::query()->where('invoice_id', $locked->id)->delete();

            $sessions = HireJobSession::query()
                ->whereIn('id', $sessionIds)
                ->whereNotIn('status', HireJobSession::TERMINAL_STATUSES)
                ->get();

            foreach ($sessions as $session) {
                $session->forceFill([
                    'status' => HireJobSession::STATUS_REWORK_REQUESTED,
                    'approved_at' => null,
                    'settled_at' => null,
                    'rework_count' => (int) $session->rework_count + 1,
                    'rework_reason' => mb_substr($reason, 0, 500),
                    'last_rework_at' => now(),
                    'metadata' => array_merge($session->metadata ?? [], ['disputed' => false]),
                ])->save();
            }

            $locked->forceFill([
                'status' => HireInvoice::STATUS_VOID,
                'voided_at' => now(),
                'void_reason' => mb_substr('Rework: '.$reason, 0, 191),
                'disputed_at' => null,
                'metadata' => [
                    ...($locked->metadata ?? []),
                    'resolution' => [
                        'type' => 'rework',
                        'note' => $reason,
                        'by' => $actor->id,
                        'at' => now()->toIso8601String(),
                        'reopened_session_ids' => $sessionIds,
                        'refunded_amount' => $refunded,
                    ],
                ],
            ])->save();

            $serviceRequest = $locked->serviceRequest;

            if ($serviceRequest !== null) {
                $this->events->record(
                    $serviceRequest,
                    $actor,
                    HireRequestEvent::TYPE_INVOICE_VOID,
                    'Support ordered rework on invoice '.$locked->number.': '.$reason,
                    ['invoice_id' => $locked->id, 'session_ids' => $sessionIds],
                );

                $this->statuses->recompute($serviceRequest);
            }

            return ['invoice' => $locked, 'request' => $serviceRequest?->refresh(), 'refunded' => $refunded];
        });

        $invoice = $result['invoice']->refresh()->load('sessions');

        foreach ([(int) $invoice->customer_id, (int) $invoice->professional_id] as $userId) {
            $this->notifications->notify(
                $userId,
                'hire.invoice_rework',
                'HireMe! rework requested',
                'Support reopened invoice '.$invoice->number.' for rework: '.$reason,
                ['service_request_id' => $invoice->service_request_id, 'invoice_id' => $invoice->id],
            );
        }

        $this->broadcastSafely(new HireInvoiceUpdated($invoice, 'invoice.rework'));

        if ($result['request'] !== null) {
            $this->broadcastSafely(new HireRequestUpdated($result['request'], 'invoice.rework', [
                'invoice_id' => $invoice->id,
            ]));
        }

        return $invoice;
    }

    public function adminVoid(User $actor, HireInvoice $invoice, string $reason): HireInvoice
    {
        if (! $actor->isAdmin()) {
            abort(403);
        }

        $reason = trim($reason);

        $result = DB::transaction(function () use ($actor, $invoice, $reason): array {
            /** @var HireInvoice $locked */
            $locked = HireInvoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $payment = $locked->payment()->lockForUpdate()->first();

            if ($locked->status === HireInvoice::STATUS_VOID) {
                abort(409, 'invoice_already_void');
            }

            if ($locked->status === HireInvoice::STATUS_PAID
                || ($payment !== null && $payment->status === Payment::STATUS_SUCCEEDED)) {
                throw ValidationException::withMessages([
                    'invoice' => ['Settled invoices cannot be voided.'],
                ]);
            }

            if ($payment !== null
                && (bool) data_get($payment->metadata, 'wallet_debited', false)
                && $payment->status !== Payment::STATUS_REFUNDED) {
                throw ValidationException::withMessages([
                    'invoice' => ['This invoice already debited the customer wallet. Use refund instead.'],
                ]);
            }

            $sessionIds = $locked->sessions()->pluck('hire_job_sessions.id')->all();
            HireInvoiceSession::query()->where('invoice_id', $locked->id)->delete();

            HireJobSession::query()
                ->whereIn('id', $sessionIds)
                ->whereNotIn('status', HireJobSession::TERMINAL_STATUSES)
                ->update([
                    'status' => HireJobSession::STATUS_CANCELLED,
                    'cancelled_at' => now(),
                    'cancelled_by' => $actor->id,
                    'cancellation_reason' => mb_substr('Invoice voided: '.$reason, 0, 191),
                ]);

            $locked->forceFill([
                'status' => HireInvoice::STATUS_VOID,
                'voided_at' => now(),
                'void_reason' => mb_substr($reason, 0, 191),
                'disputed_at' => null,
                'metadata' => [
                    ...($locked->metadata ?? []),
                    'resolution' => [
                        'type' => 'void',
                        'note' => $reason,
                        'by' => $actor->id,
                        'at' => now()->toIso8601String(),
                    ],
                ],
            ])->save();

            $serviceRequest = $locked->serviceRequest;

            if ($serviceRequest !== null) {
                $this->events->record(
                    $serviceRequest,
                    $actor,
                    HireRequestEvent::TYPE_INVOICE_VOID,
                    'Support voided invoice '.$locked->number.': '.$reason,
                    ['invoice_id' => $locked->id],
                );

                $this->cancelRequestIfFinished($serviceRequest, $reason);
            }

            return ['invoice' => $locked, 'request' => $serviceRequest];
        });

        $invoice = $result['invoice']->refresh()->load('sessions');

        foreach ([(int) $invoice->customer_id, (int) $invoice->professional_id] as $userId) {
            $this->notifications->notify(
                $userId,
                'hire.invoice_voided',
                'HireMe! invoice voided',
                'Invoice '.$invoice->number.' was voided by support: '.$reason,
                ['service_request_id' => $invoice->service_request_id, 'invoice_id' => $invoice->id],
            );
        }

        $this->broadcastSafely(new HireInvoiceUpdated($invoice, 'invoice.void'));

        if ($result['request'] !== null) {
            $this->broadcastSafely(new HireRequestUpdated($result['request']->refresh(), 'invoice.void', [
                'invoice_id' => $invoice->id,
            ]));
        }

        return $invoice;
    }

    private function refundWalletCapture(HireInvoice $invoice, Payment $payment, User $actor): int
    {
        if (! (bool) data_get($payment->metadata, 'wallet_debited', false)
            || $payment->status === Payment::STATUS_REFUNDED) {
            return 0;
        }

        $customer = User::query()->findOrFail((int) $invoice->customer_id);

        $this->wallets->credit(
            $customer,
            (int) $invoice->total,
            WalletTransaction::REASON_HIRE_REFUND,
            $invoice,
            'HireMe! refund: '.$invoice->number,
            [
                'purpose' => 'hire_me_refund',
                'invoice_id' => $invoice->id,
                'service_request_id' => $invoice->service_request_id,
                'refunded_by' => $actor->id,
            ],
        );

        $payment->forceFill([
            'status' => Payment::STATUS_REFUNDED,
            'refunded_at' => now(),
            'metadata' => [...($payment->metadata ?? []), 'refunded_by' => $actor->id],
        ])->save();

        return (int) $invoice->total;
    }

    /**
     * The request projector treats any session flagged `metadata.disputed` as
     * disputed, so resolving an invoice must clear the flag or the request
     * would stay disputed after release.
     *
     * @param  list<int>  $sessionIds
     */
    private function clearDisputeFlags(array $sessionIds): void
    {
        HireJobSession::query()
            ->whereIn('id', $sessionIds)
            ->get()
            ->each(function (HireJobSession $session): void {
                $metadata = $session->metadata ?? [];

                if (! array_key_exists('disputed', $metadata)) {
                    return;
                }

                unset($metadata['disputed']);

                $session->forceFill(['metadata' => $metadata === [] ? null : $metadata])->save();
            });
    }

    private function cancelRequestIfFinished(HireServiceRequest $serviceRequest, string $reason): void
    {
        $stillOpen = HireJobSession::query()
            ->where('request_id', $serviceRequest->id)
            ->whereNotIn('status', HireJobSession::TERMINAL_STATUSES)
            ->exists();

        if ($stillOpen) {
            $this->statuses->recompute($serviceRequest);

            return;
        }

        $serviceRequest->forceFill([
            'status' => HireServiceRequest::STATUS_CANCELLED,
            'cancelled_at' => now(),
            'cancelled_by' => 'admin',
            'cancellation_reason' => mb_substr($reason, 0, 255),
            'active_session_id' => null,
            'last_activity_at' => now(),
        ])->save();
    }

    /**
     * @return array{invoice: HireInvoice, settlement: array<string, mixed>, request: ?HireServiceRequest}
     */
    private function settleInvoice(
        User $actor,
        HireInvoice $invoice,
        bool $isAdmin,
        bool $fromGateway = false,
    ): array {
        $result = DB::transaction(function () use ($actor, $invoice, $isAdmin, $fromGateway): array {
            /** @var HireInvoice $locked */
            $locked = HireInvoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $professional = $isAdmin
                ? User::query()->findOrFail((int) $locked->professional_id)
                : $actor;

            if (! $isAdmin && (int) $locked->professional_id !== $actor->id) {
                abort(403);
            }

            if ($locked->status === HireInvoice::STATUS_PAID) {
                return [
                    'invoice' => $locked,
                    'settlement' => (array) data_get($locked->metadata, 'settlement', []),
                    'request' => $locked->serviceRequest,
                ];
            }

            $payment = $locked->payment()->lockForUpdate()->first();

            // A dispute can be opened after the professional already confirmed
            // receipt. Support then only needs to restore the paid state.
            if ($locked->status === HireInvoice::STATUS_DISPUTED
                && $payment !== null
                && $payment->status === Payment::STATUS_SUCCEEDED
                && $locked->paid_at !== null) {
                $sessionIds = $locked->sessions()->pluck('hire_job_sessions.id')->all();

                HireJobSession::query()
                    ->whereIn('id', $sessionIds)
                    ->update(['status' => HireJobSession::STATUS_SETTLED, 'settled_at' => now()]);

                $this->clearDisputeFlags($sessionIds);

                $locked->forceFill([
                    'status' => HireInvoice::STATUS_PAID,
                    'disputed_at' => null,
                    'metadata' => [
                        ...($locked->metadata ?? []),
                        'resolution' => [
                            'type' => 'release',
                            'by' => $actor->id,
                            'at' => now()->toIso8601String(),
                        ],
                    ],
                ])->save();

                $serviceRequest = $locked->serviceRequest;

                if ($serviceRequest !== null) {
                    $this->events->record(
                        $serviceRequest,
                        $actor,
                        HireRequestEvent::TYPE_INVOICE_RELEASED,
                        'Support restored invoice '.$locked->number.' as paid.',
                        ['invoice_id' => $locked->id],
                    );

                    $this->statuses->recompute($serviceRequest);
                }

                return [
                    'invoice' => $locked,
                    'settlement' => (array) data_get($locked->metadata, 'settlement', []),
                    'request' => $serviceRequest?->refresh(),
                ];
            }

            if ($payment === null) {
                if (! $isAdmin) {
                    abort(409, 'invoice_not_payment_sent');
                }

                $payment = Payment::query()->create([
                    'user_id' => (int) $locked->customer_id,
                    'gateway' => 'manual',
                    'gateway_reference' => 'manual_'.strtoupper(bin2hex(random_bytes(8))),
                    'amount' => (int) $locked->total,
                    'currency' => $locked->currency,
                    'status' => Payment::STATUS_PENDING,
                    'description' => 'HireMe! invoice '.$locked->number.' recorded by support',
                    'subject_type' => $locked->getMorphClass(),
                    'subject_id' => $locked->id,
                    'metadata' => [
                        'purpose' => 'hire_me_invoice',
                        'invoice_id' => $locked->id,
                        'recorded_by_admin' => $actor->id,
                    ],
                    'reported_at' => now(),
                ]);

                $locked->forceFill([
                    'payment_id' => $payment->id,
                    'payment_channel' => $locked->payment_channel ?? 'manual',
                ])->save();
            }

            $allowedStatuses = ($isAdmin || $fromGateway)
                ? [
                    HireInvoice::STATUS_PAYMENT_SENT,
                    HireInvoice::STATUS_ISSUED,
                    HireInvoice::STATUS_OVERDUE,
                    HireInvoice::STATUS_DISPUTED,
                ]
                : [HireInvoice::STATUS_PAYMENT_SENT];

            if (! in_array($locked->status, $allowedStatuses, true)) {
                abort(409, $isAdmin ? 'invalid_state' : 'invoice_not_payment_sent');
            }

            $channel = (string) ($locked->payment_channel ?? $payment->gateway);
            $gross = (int) $locked->total;
            $commission = (int) $locked->platform_fee;
            $payout = (int) $locked->professional_payout;
            $walletDebited = (bool) data_get($payment->metadata, 'wallet_debited', false);
            $walletSettled = $walletDebited || $fromGateway;

            $teamSettlement = $this->teamEconomy->settleInvoiceTeam($locked, $payout, $walletSettled);

            $settlement = [
                'mode' => $fromGateway ? 'gateway' : ($walletDebited ? 'wallet' : 'external'),
                'channel' => $channel,
                'gross' => $gross,
                'commission_bps' => (int) $locked->commission_bps,
                'commission' => $commission,
                'professional_payout' => $payout,
                'wallet_debit' => 0,
                'wallet_credited' => 0,
                'wallet_balance' => null,
                'released_by' => $isAdmin ? $actor->id : null,
                'team' => $teamSettlement,
            ];

            if ($walletSettled) {
                if ($teamSettlement === null) {
                    $this->wallets->credit(
                        $professional,
                        $payout,
                        WalletTransaction::REASON_HIRE_EARNING,
                        $locked,
                        'HireMe! payout: '.$locked->number,
                        [
                            'purpose' => 'hire_me_payout',
                            'invoice_id' => $locked->id,
                            'service_request_id' => $locked->service_request_id,
                        ],
                    );
                }

                $this->wallets->recordHireFee(
                    $commission,
                    $locked,
                    'HireMe! commission: '.$locked->number,
                    [
                        'invoice_id' => $locked->id,
                        'service_request_id' => $locked->service_request_id,
                    ],
                );

                $settlement['wallet_credited'] = $teamSettlement !== null
                    ? (int) ($teamSettlement['wallet_credited'] ?? 0)
                    : $payout;
            } else {
                $limit = max(0, (int) config('atutu.hire_me.commission_credit_limit', 50000));
                $balance = (int) $this->wallets->wallet($professional)->balance;

                if ($balance - $commission < -$limit) {
                    $profile = HireProfile::query()->where('user_id', $professional->id)->first();

                    if ($profile !== null) {
                        $profile->forceFill([
                            'jobs_blocked_at' => now(),
                            'jobs_blocked_reason' => 'Commission debt exceeded the credit limit.',
                        ])->save();
                    }

                    abort(409, 'commission_limit_reached');
                }

                $this->wallets->debit(
                    $professional,
                    $commission,
                    WalletTransaction::REASON_HIRE_COMMISSION,
                    $locked,
                    'HireMe! commission: '.$locked->number,
                    [
                        'purpose' => 'hire_me_commission',
                        'invoice_id' => $locked->id,
                        'service_request_id' => $locked->service_request_id,
                    ],
                    true,
                );

                $settlement['wallet_debit'] = $commission;
            }

            $settlement['wallet_balance'] = (int) $this->wallets->wallet($professional)->balance;

            $payment->forceFill([
                'status' => Payment::STATUS_SUCCEEDED,
                'confirmed_at' => now(),
                'confirmed_by' => $actor->id,
                'paid_at' => now(),
            ])->save();

            $locked->forceFill([
                'status' => HireInvoice::STATUS_PAID,
                'paid_at' => now(),
                'professional_received_at' => now(),
                'commission_status' => HireInvoice::COMMISSION_COLLECTED,
                'commission_collected_at' => now(),
                'payment_channel' => $channel,
                'disputed_at' => null,
                'metadata' => array_merge(
                    $locked->metadata ?? [],
                    ['settlement' => $settlement],
                    $isAdmin ? ['settled_by_admin' => $actor->id] : [],
                ),
            ])->save();

            $sessionIds = $locked->sessions()->pluck('hire_job_sessions.id')->all();

            HireJobSession::query()
                ->whereIn('id', $sessionIds)
                ->whereIn('status', [HireJobSession::STATUS_PAYMENT_PENDING, HireJobSession::STATUS_APPROVED])
                ->update([
                    'status' => HireJobSession::STATUS_SETTLED,
                    'settled_at' => now(),
                ]);

            $this->clearDisputeFlags($sessionIds);

            $serviceRequest = $locked->serviceRequest;
            $profile = HireProfile::query()->where('user_id', $professional->id)->lockForUpdate()->first();

            if ($profile !== null) {
                $profileEarnings = $teamSettlement !== null
                    ? (int) ($teamSettlement['lead_amount'] ?? 0)
                    : ($walletSettled ? $payout : $gross - $commission);

                $profile->forceFill([
                    'total_earnings' => (int) $profile->total_earnings + $profileEarnings,
                ])->save();
            }

            $requestAfter = null;

            if ($serviceRequest !== null) {
                if ($profile !== null) {
                    $profile->forceFill([
                        'jobs_blocked_at' => null,
                        'jobs_blocked_reason' => null,
                    ])->save();
                }

                $this->events->record(
                    $serviceRequest,
                    $actor,
                    HireRequestEvent::TYPE_INVOICE_PAID,
                    $fromGateway
                        ? 'Provider payment confirmed for invoice '.$locked->number.'.'
                        : ($isAdmin
                            ? 'Support recorded payment for invoice '.$locked->number.'.'
                            : 'Professional confirmed receipt for invoice '.$locked->number.'.'),
                    [
                        'invoice_id' => $locked->id,
                        'channel' => $channel,
                        'commission' => $commission,
                        'released_by_admin' => $isAdmin ? $actor->id : null,
                    ],
                );

                $requestAfter = $this->statuses->recompute($serviceRequest);

                if ($requestAfter->status === HireServiceRequest::STATUS_COMPLETED) {
                    $requestAfter->forceFill(['rating_due' => true])->save();

                    if ($profile !== null) {
                        $profile->forceFill([
                            'jobs_completed' => (int) $profile->jobs_completed + 1,
                        ])->save();
                    }
                }
            }

            if ($locked->customer !== null) {
                $this->loyalty->awardSpend(
                    $locked->customer,
                    (int) $locked->total,
                    LoyaltyTransaction::SOURCE_HIRE_INVOICE,
                    (int) $locked->id,
                    'HireMe invoice '.$locked->number,
                );
            }

            return ['invoice' => $locked, 'settlement' => $settlement, 'request' => $requestAfter];
        });

        $invoice = $result['invoice']->refresh()->load('sessions');
        $serviceRequest = $result['request'];

        $this->notifications->notify(
            (int) $invoice->customer_id,
            'hire.payment_received',
            'HireMe! payment confirmed',
            $isAdmin
                ? 'Support confirmed payment for invoice '.$invoice->number.'.'
                : 'The professional confirmed receipt for invoice '.$invoice->number.'.',
            [
                'service_request_id' => $invoice->service_request_id,
                'invoice_id' => $invoice->id,
                'rating_due' => (bool) ($serviceRequest?->rating_due ?? false),
            ],
        );

        $this->notifications->notify(
            (int) $invoice->professional_id,
            'hire.commission_collected',
            'HireMe! commission collected',
            'Commission of '.number_format((int) $result['settlement']['commission']).' '
                .$invoice->currency.' was recorded for invoice '.$invoice->number.'.'
                .($isAdmin ? ' Support recorded this settlement.' : ''),
            [
                'service_request_id' => $invoice->service_request_id,
                'invoice_id' => $invoice->id,
                'fee' => (int) $result['settlement']['commission'],
                'wallet_balance' => $result['settlement']['wallet_balance'],
            ],
        );

        $this->broadcastSafely(new HireInvoiceUpdated($invoice, 'invoice.paid'));

        if ($serviceRequest !== null) {
            $this->broadcastSafely(new HireRequestUpdated($serviceRequest->refresh(), 'invoice.paid', [
                'invoice_id' => $invoice->id,
            ]));
        }

        foreach ($invoice->sessions as $settledSession) {
            $this->broadcastSafely(new HireSessionUpdated($settledSession, 'session.settled'));
        }

        return [
            'invoice' => $invoice,
            'settlement' => $result['settlement'],
            'request' => $serviceRequest?->refresh(),
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function dispute(User $actor, HireInvoice $invoice, array $attributes): HireInvoice
    {
        $invoice->refresh();
        $serviceRequest = $invoice->serviceRequest;

        if ($serviceRequest === null || ! $serviceRequest->isParticipant($actor)) {
            abort(403);
        }

        if ($invoice->isVoid()) {
            abort(409, 'invalid_state');
        }

        DB::transaction(function () use ($actor, $invoice, $serviceRequest, $attributes): void {
            $invoice->forceFill([
                'status' => HireInvoice::STATUS_DISPUTED,
                'disputed_at' => now(),
                'metadata' => [
                    ...($invoice->metadata ?? []),
                    'dispute' => [
                        'reason' => $attributes['reason'] ?? null,
                        'evidence' => $attributes['evidence'] ?? [],
                        'opened_by' => $actor->id,
                        'opened_at' => now()->toIso8601String(),
                    ],
                ],
            ])->save();

            HireJobSession::query()
                ->whereIn('id', $invoice->sessions()->pluck('hire_job_sessions.id'))
                ->get()
                ->each(function (HireJobSession $session): void {
                    $session->forceFill([
                        'metadata' => [...($session->metadata ?? []), 'disputed' => true],
                    ])->save();
                });

            $this->events->record(
                $serviceRequest,
                $actor,
                HireRequestEvent::TYPE_INVOICE_DISPUTED,
                'Invoice '.$invoice->number.' was disputed.',
                ['invoice_id' => $invoice->id, 'reason' => $attributes['reason'] ?? null],
            );

            $this->statuses->recompute($serviceRequest);
        });

        $counterpartyId = $actor->id === $invoice->customer_id
            ? (int) $invoice->professional_id
            : (int) $invoice->customer_id;

        $this->notifications->notify(
            $counterpartyId,
            'hire.invoice_disputed',
            'HireMe! payment disputed',
            'Invoice '.$invoice->number.' was placed in dispute.',
            ['service_request_id' => $invoice->service_request_id, 'invoice_id' => $invoice->id],
        );

        $this->broadcastSafely(new HireInvoiceUpdated($invoice->refresh(), 'invoice.disputed'));

        if ($serviceRequest !== null) {
            $this->broadcastSafely(new HireRequestUpdated($serviceRequest->refresh(), 'invoice.disputed'));
        }

        return $invoice->refresh();
    }

    public function voidInvoice(User $actor, HireInvoice $invoice, string $reason): HireInvoice
    {
        if (! $invoice->isPayable()) {
            abort(409, 'invalid_state');
        }

        $invoice->forceFill([
            'status' => HireInvoice::STATUS_VOID,
            'voided_at' => now(),
            'void_reason' => $reason,
            'metadata' => [
                ...($invoice->metadata ?? []),
                'voided_by' => $actor->id,
            ],
        ])->save();

        $serviceRequest = $invoice->serviceRequest;

        if ($serviceRequest !== null) {
            $this->events->record(
                $serviceRequest,
                $actor,
                HireRequestEvent::TYPE_INVOICE_VOID,
                'Invoice '.$invoice->number.' was voided: '.$reason,
                ['invoice_id' => $invoice->id],
            );

            $this->statuses->recompute($serviceRequest);
        }

        $this->broadcastSafely(new HireInvoiceUpdated($invoice->refresh(), 'invoice.void'));

        return $invoice->refresh();
    }
}
