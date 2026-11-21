<?php

namespace App\Modules\HireMe\Http\Controllers;

use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\HireMe\Services\HireAdminMetrics;
use App\Modules\HireMe\Services\HireSettlementService;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class HireAdminController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'resolved', 'all'])],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $status = $validated['status'] ?? 'open';
        $limit = (int) ($validated['limit'] ?? 40);

        $invoices = HireInvoice::query()
            ->with(['serviceRequest', 'customer', 'professional', 'sessions'])
            ->when($status === 'open', fn ($query) => $query
                ->where('status', HireInvoice::STATUS_DISPUTED))
            ->when($status === 'resolved', fn ($query) => $query
                ->whereNotNull('disputed_at')
                ->whereIn('status', [HireInvoice::STATUS_PAID, HireInvoice::STATUS_VOID]))
            ->when($status === 'all', fn ($query) => $query
                ->whereNotNull('disputed_at'))
            ->when(isset($validated['before_id']), fn ($query) => $query
                ->where('id', '<', (int) $validated['before_id']))
            ->latest('id')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => $invoices
                ->map(fn (HireInvoice $invoice) => $this->invoicePayload($invoice))
                ->values()
                ->all(),
            'meta' => [
                'status' => $status,
                'next_before_id' => $invoices->count() === $limit ? $invoices->last()->id : null,
            ],
        ]);
    }

    public function resolve(
        Request $request,
        HireInvoice $invoice,
        HireSettlementService $settlements,
        AuditLogger $audit,
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'resolution' => ['required', Rule::in(['release', 'refund', 'rework'])],
            'note' => [
                'nullable',
                'string',
                'max:500',
                Rule::requiredIf(in_array($request->input('resolution'), ['refund', 'rework'], true)),
            ],
        ]);

        if ($invoice->status !== HireInvoice::STATUS_DISPUTED) {
            abort(409, 'invalid_state');
        }

        $serviceRequest = null;

        switch ($validated['resolution']) {
            case 'release':
                $result = $settlements->adminSettle($request->user(), $invoice);
                $invoice = $result['invoice'];
                $serviceRequest = $result['request'];
                break;
            case 'refund':
                $invoice = $settlements->adminRefund($request->user(), $invoice, (string) $validated['note']);
                break;
            case 'rework':
                $invoice = $settlements->adminRework($request->user(), $invoice, (string) $validated['note']);
                break;
        }

        $invoice->refresh()->load(['serviceRequest', 'customer', 'professional', 'sessions']);
        $serviceRequest ??= $invoice->serviceRequest;

        $audit->log('admin.hire_dispute_resolved', $request->user(), $invoice, [
            'resolution' => $validated['resolution'],
            'note' => $validated['note'] ?? null,
            'service_request_id' => $invoice->service_request_id,
        ]);

        return response()->json([
            'data' => [
                'invoice' => $this->invoicePayload($invoice),
                'resolution' => $validated['resolution'],
                'request' => $this->requestPayload($serviceRequest),
            ],
        ]);
    }

    public function voidInvoice(
        Request $request,
        HireInvoice $invoice,
        HireSettlementService $settlements,
        AuditLogger $audit,
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $invoice = $settlements->adminVoid($request->user(), $invoice, $validated['reason']);
        $invoice->refresh()->load(['serviceRequest', 'customer', 'professional', 'sessions']);

        $audit->log('admin.hire_invoice_voided', $request->user(), $invoice, [
            'invoice' => $invoice->number,
            'reason' => $validated['reason'],
        ]);

        return response()->json([
            'data' => [
                'invoice' => $this->invoicePayload($invoice),
                'request' => $this->requestPayload($invoice->serviceRequest),
            ],
        ]);
    }

    public function settleOffline(
        Request $request,
        HireInvoice $invoice,
        HireSettlementService $settlements,
        AuditLogger $audit,
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $result = $settlements->adminSettle($request->user(), $invoice);
        $invoice = $result['invoice']->refresh()->load(['serviceRequest', 'customer', 'professional', 'sessions']);

        $audit->log('admin.hire_invoice_settled_offline', $request->user(), $invoice, [
            'invoice' => $invoice->number,
            'note' => $validated['note'] ?? null,
            'settlement' => $result['settlement'],
        ]);

        return response()->json([
            'data' => [
                'invoice' => $this->invoicePayload($invoice),
                'settlement' => $result['settlement'],
                'request' => $this->requestPayload($result['request']),
            ],
        ]);
    }

    public function metrics(Request $request, HireAdminMetrics $metrics): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json([
            'data' => [
                'overview' => $metrics->overview(),
                'professions' => $metrics->professionBreakdown(20),
                'ratings' => $metrics->ratingDistribution(),
                'stuck_settlements' => HireInvoice::query()
                    ->where('status', HireInvoice::STATUS_PAID)
                    ->where('commission_status', HireInvoice::COMMISSION_PENDING)
                    ->count(),
                'config' => [
                    'currency' => (string) config('atutu.hire_me.currency', 'MMK'),
                    'commission_bps' => (int) config('atutu.hire_me.commission_bps', 1000),
                    'commission_credit_limit' => (int) config('atutu.hire_me.commission_credit_limit', 50000),
                    'posting_fee' => (int) config('atutu.hire_me.posting_fee', 0),
                    'posting_fee_refund_window_minutes' => (int) config('atutu.hire_me.posting_fee_refund_window_minutes', 0),
                    'offer_ttl_minutes' => (int) config('atutu.hire_me.offer_ttl_minutes', 1440),
                    'auto_approve_hours' => (int) config('atutu.hire_me.auto_approve_hours', 0),
                    'payment_confirmation_hours' => (int) config('atutu.hire_me.payment_confirmation_hours', 48),
                ],
            ],
        ]);
    }

    public function adjustWallet(
        Request $request,
        HireProfile $profile,
        WalletService $wallets,
        AuditLogger $audit,
        NotificationService $notifications,
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'type' => ['required', Rule::in([WalletTransaction::TYPE_CREDIT, WalletTransaction::TYPE_DEBIT])],
            'amount' => ['required', 'integer', 'min:1', 'max:100000000'],
            'description' => ['required', 'string', 'max:255'],
        ]);

        $user = $profile->user;

        if ($user === null) {
            abort(422, 'profile_user_missing');
        }

        $metadata = [
            'admin_id' => $request->user()->id,
            'admin_email' => $request->user()->email,
            'source' => 'hire_admin',
            'hire_profile_id' => $profile->id,
        ];

        $transaction = $validated['type'] === WalletTransaction::TYPE_CREDIT
            ? $wallets->credit(
                $user,
                (int) $validated['amount'],
                WalletTransaction::REASON_ADJUSTMENT,
                $profile,
                $validated['description'],
                $metadata,
            )
            : $wallets->debit(
                $user,
                (int) $validated['amount'],
                WalletTransaction::REASON_ADJUSTMENT,
                $profile,
                $validated['description'],
                $metadata,
            );

        $audit->log('admin.hire_profile_wallet_adjusted', $request->user(), $profile, [
            'type' => $validated['type'],
            'amount' => (int) $validated['amount'],
            'description' => $validated['description'],
            'balance_after' => (int) $transaction->balance_after,
        ]);

        $notifications->notify(
            $user->id,
            'wallet.adjusted',
            'Wallet updated',
            $validated['description'],
            ['wallet_transaction_id' => $transaction->id, 'amount' => (int) $validated['amount']],
        );

        return response()->json([
            'data' => [
                'profile' => $this->profilePayload($profile->refresh()),
                'wallet' => $wallets->summary($user),
                'transaction' => [
                    'id' => $transaction->id,
                    'type' => $transaction->type,
                    'amount' => (int) $transaction->amount,
                    'balance_after' => (int) $transaction->balance_after,
                    'description' => $transaction->description,
                ],
            ],
        ]);
    }

    public function commission(Request $request, HireProfile $profile, AuditLogger $audit): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'commission_bps' => ['present', 'nullable', 'integer', 'min:0', 'max:5000'],
        ]);

        $before = $profile->commission_bps;

        $profile->forceFill([
            'commission_bps' => $validated['commission_bps'] === null ? null : (int) $validated['commission_bps'],
        ])->save();

        $audit->log('admin.hire_profile_commission_updated', $request->user(), $profile, [
            'before' => $before,
            'after' => $profile->commission_bps,
            'effective_bps' => $profile->effectiveCommissionBps(),
        ]);

        return response()->json([
            'data' => [
                'profile' => $this->profilePayload($profile->refresh()),
            ],
        ]);
    }

    public function unblock(
        Request $request,
        HireProfile $profile,
        AuditLogger $audit,
        NotificationService $notifications,
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $wasBlocked = $profile->jobs_blocked_at !== null;

        $profile->forceFill([
            'jobs_blocked_at' => null,
            'jobs_blocked_reason' => null,
        ])->save();

        $audit->log('admin.hire_profile_unblocked', $request->user(), $profile, [
            'reason' => $validated['reason'] ?? null,
            'was_blocked' => $wasBlocked,
        ]);

        if ($wasBlocked) {
            $notifications->notify(
                $profile->user_id,
                'hire.profile_unblocked',
                'Your HireMe! jobs are unblocked',
                'Support lifted the block on accepting new jobs. Keep your commission balance current to avoid another block.',
                ['profile_id' => $profile->id],
            );
        }

        return response()->json([
            'data' => [
                'profile' => $this->profilePayload($profile->refresh()),
                'was_blocked' => $wasBlocked,
            ],
        ]);
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()?->isAdmin(), 403, 'admin_only');
    }

    /**
     * @return array<string, mixed>
     */
    private function invoicePayload(HireInvoice $invoice): array
    {
        return [
            'id' => $invoice->id,
            'number' => $invoice->number,
            'service_request_id' => $invoice->service_request_id,
            'status' => $invoice->status,
            'currency' => $invoice->currency,
            'subtotal' => (int) $invoice->subtotal,
            'platform_fee' => (int) $invoice->platform_fee,
            'total' => (int) $invoice->total,
            'professional_payout' => (int) $invoice->professional_payout,
            'commission_bps' => (int) $invoice->commission_bps,
            'commission_status' => $invoice->commission_status,
            'payment_channel' => $invoice->payment_channel,
            'issued_at' => optional($invoice->issued_at)->toIso8601String(),
            'due_at' => optional($invoice->due_at)->toIso8601String(),
            'disputed_at' => optional($invoice->disputed_at)->toIso8601String(),
            'paid_at' => optional($invoice->paid_at)->toIso8601String(),
            'voided_at' => optional($invoice->voided_at)->toIso8601String(),
            'void_reason' => $invoice->void_reason,
            'customer' => $this->userPayload($invoice->customer),
            'professional' => $this->userPayload($invoice->professional),
            'request' => $invoice->serviceRequest === null ? null : [
                'id' => $invoice->serviceRequest->id,
                'code' => $invoice->serviceRequest->code,
                'title' => $invoice->serviceRequest->title,
                'status' => $invoice->serviceRequest->status,
            ],
            'session_ids' => $invoice->relationLoaded('sessions')
                ? $invoice->sessions->pluck('id')->values()->all()
                : [],
            'dispute' => data_get($invoice->metadata, 'dispute'),
            'resolution' => data_get($invoice->metadata, 'resolution'),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function requestPayload(?HireServiceRequest $serviceRequest): ?array
    {
        if ($serviceRequest === null) {
            return null;
        }

        return [
            'id' => $serviceRequest->id,
            'code' => $serviceRequest->code,
            'status' => $serviceRequest->status,
            'payment_status' => $serviceRequest->payment_status,
            'rating_due' => (bool) $serviceRequest->rating_due,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function profilePayload(HireProfile $profile): array
    {
        return [
            'id' => $profile->id,
            'user_id' => $profile->user_id,
            'status' => $profile->status,
            'commission_bps' => $profile->commission_bps === null ? null : (int) $profile->commission_bps,
            'effective_commission_bps' => $profile->effectiveCommissionBps(),
            'jobs_blocked_at' => optional($profile->jobs_blocked_at)->toIso8601String(),
            'jobs_blocked_reason' => $profile->jobs_blocked_reason,
            'rating_avg' => (float) $profile->rating_avg,
            'ratings_count' => (int) $profile->ratings_count,
            'jobs_completed' => (int) $profile->jobs_completed,
            'total_earnings' => (int) $profile->total_earnings,
            'is_online' => (bool) $profile->is_online,
            'available_now' => (bool) $profile->available_now,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function userPayload(?User $user): ?array
    {
        if ($user === null) {
            return null;
        }

        return [
            'id' => $user->id,
            'name' => $user->displayName(),
            'phone' => $user->phone,
        ];
    }
}
