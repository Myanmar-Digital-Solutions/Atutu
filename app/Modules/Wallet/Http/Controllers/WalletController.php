<?php

namespace App\Modules\Wallet\Http\Controllers;

use App\Modules\Bills\Models\BillPayment;
use App\Modules\Payments\Http\Resources\PaymentMethodResource;
use App\Modules\Payments\Http\Resources\PaymentResource;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\HostedPaymentService;
use App\Modules\Payments\Support\PaymentReceiptStorage;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Http\Resources\UserResource;
use App\Modules\Wallet\Http\Resources\WalletTransferResource;
use App\Modules\Wallet\Http\Resources\WalletWithdrawalResource;
use App\Modules\Wallet\Models\RedPacket;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Models\WalletTransfer;
use App\Modules\Wallet\Models\WalletWithdrawal;
use App\Modules\Wallet\Services\WalletPayCodeService;
use App\Modules\Wallet\Services\WalletSecurityService;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Services\WalletTransferService;
use App\Modules\Wallet\Support\WalletTransactionPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class WalletController extends Controller
{
    public function show(
        Request $request,
        WalletService $wallet,
        WalletTransactionPresenter $presenter,
    ): JsonResponse {
        $overview = $wallet->overview($request->user());

        $overview['recent'] = collect($overview['recent'])
            ->map(fn (WalletTransaction $transaction) => $presenter->present($transaction))
            ->values()
            ->all();

        return response()->json($overview);
    }

    public function transactions(
        Request $request,
        WalletService $wallet,
        WalletTransactionPresenter $presenter,
    ): JsonResponse {
        $validated = $request->validate([
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'q' => ['nullable', 'string', 'max:80'],
            'type' => ['nullable', 'in:credit,debit'],
            'direction' => ['nullable', 'in:in,out'],
            'reason' => ['nullable', 'string', 'max:40'],
            'status' => ['nullable', 'string', 'max:20'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'min_amount' => ['nullable', 'integer', 'min:0'],
            'max_amount' => ['nullable', 'integer', 'min:0'],
        ]);

        $limit = (int) ($validated['limit'] ?? 30);
        $model = $wallet->wallet($request->user());

        $query = WalletTransaction::query()
            ->with('reference')
            ->where('wallet_id', $model->id)
            ->latest('id');

        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }

        if (isset($validated['direction'])) {
            $query->where('type', $validated['direction'] === 'in'
                ? WalletTransaction::TYPE_CREDIT
                : WalletTransaction::TYPE_DEBIT);
        } elseif (isset($validated['type'])) {
            $query->where('type', $validated['type']);
        }

        if (isset($validated['reason'])) {
            $query->where('reason', $validated['reason']);
        }

        if (isset($validated['from'])) {
            $query->where('created_at', '>=', $validated['from'].' 00:00:00');
        }

        if (isset($validated['to'])) {
            $query->where('created_at', '<=', $validated['to'].' 23:59:59');
        }

        if (isset($validated['min_amount'])) {
            $query->where('amount', '>=', (int) $validated['min_amount']);
        }

        if (isset($validated['max_amount'])) {
            $query->where('amount', '<=', (int) $validated['max_amount']);
        }

        if (isset($validated['status'])) {
            $this->filterByReferenceStatus($query, $validated['status']);
        }

        if (isset($validated['q']) && trim($validated['q']) !== '') {
            $this->filterBySearch($query, trim($validated['q']));
        }

        $totals = (clone $query)
            ->reorder()
            ->selectRaw("COALESCE(SUM(CASE WHEN type = 'credit' THEN amount ELSE 0 END), 0) as total_in")
            ->selectRaw("COALESCE(SUM(CASE WHEN type = 'debit' THEN amount ELSE 0 END), 0) as total_out")
            ->first();

        $transactions = $query->limit($limit + 1)->get();
        $hasMore = $transactions->count() > $limit;

        return response()->json([
            'data' => $transactions
                ->take($limit)
                ->map(fn (WalletTransaction $transaction) => $presenter->present($transaction))
                ->values()
                ->all(),
            'has_more' => $hasMore,
            'balance' => $model->balance,
            'currency' => $model->currency,
            'totals' => [
                'in' => (int) ($totals->total_in ?? 0),
                'out' => (int) ($totals->total_out ?? 0),
            ],
            'filters' => $validated,
        ]);
    }

    public function transaction(
        Request $request,
        WalletTransaction $transaction,
        WalletService $wallet,
        WalletTransactionPresenter $presenter,
    ): JsonResponse {
        $model = $wallet->wallet($request->user());

        if ($transaction->wallet_id !== $model->id) {
            abort(404);
        }

        $transaction->loadMissing('reference');

        return response()->json([
            'transaction' => $presenter->present($transaction),
            'receipt' => $this->receiptPayload($transaction),
        ]);
    }

    public function receipt(
        Request $request,
        WalletTransaction $transaction,
        WalletService $wallet,
    ): JsonResponse {
        $model = $wallet->wallet($request->user());

        if ($transaction->wallet_id !== $model->id) {
            abort(404);
        }

        $transaction->loadMissing('reference');

        return response()->json([
            'receipt' => $this->receiptPayload($transaction),
            'wallet' => $wallet->account($request->user()),
        ]);
    }

    public function depositOptions(Request $request): JsonResponse
    {
        $methods = PaymentMethod::query()
            ->where('user_id', $request->user()->id)
            ->where('status', PaymentMethod::STATUS_ACTIVE)
            ->latest('id')
            ->get();

        return response()->json([
            'currency' => (string) config('atutu.payments.currency', 'ATT'),
            'min_amount' => (int) config('atutu.payments.min_topup', 1000),
            'max_amount' => (int) config('atutu.payments.max_topup', 5000000),
            'methods' => $methods
                ->map(fn (PaymentMethod $method) => (new PaymentMethodResource($method))->resolve($request))
                ->values()
                ->all(),
            'providers' => array_values((array) config('atutu.payments.receive_accounts', [])),
            'requires_receipt' => true,
            'note' => 'Transfer the exact amount, then upload the payment slip. Deposits are credited after review.',
        ]);
    }

    public function deposits(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'status' => ['nullable', 'in:pending,succeeded,failed,cancelled,refunded'],
        ]);

        $limit = (int) ($validated['limit'] ?? 30);

        $query = $request->user()->payments()
            ->with('paymentMethod')
            ->where('gateway', 'manual')
            ->latest('id');

        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }

        if (isset($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        $payments = $query->limit($limit + 1)->get();
        $hasMore = $payments->count() > $limit;

        return response()->json([
            'data' => $payments
                ->take($limit)
                ->map(fn (Payment $payment) => $this->depositPayload($payment, $request))
                ->values()
                ->all(),
            'has_more' => $hasMore,
        ]);
    }

    public function storeDeposit(
        Request $request,
        WalletService $wallet,
        PaymentReceiptStorage $receipts,
    ): JsonResponse {
        $validated = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'payment_method_id' => ['nullable', 'integer', 'exists:payment_methods,id'],
            'provider' => ['nullable', 'string', 'max:80'],
            'sender_name' => ['nullable', 'string', 'max:120'],
            'sender_phone' => ['nullable', 'string', 'max:30'],
            'transaction_reference' => ['nullable', 'string', 'max:120'],
            'paid_at' => ['nullable', 'date'],
            'receipt' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
        ]);

        if (empty($validated['payment_method_id']) && empty($validated['provider'])) {
            throw ValidationException::withMessages([
                'payment_method_id' => ['Choose a deposit method or transfer provider.'],
            ]);
        }

        $user = $request->user();
        $method = null;
        $account = null;

        if (! empty($validated['payment_method_id'])) {
            $method = PaymentMethod::query()
                ->where('user_id', $user->id)
                ->where('status', PaymentMethod::STATUS_ACTIVE)
                ->findOrFail((int) $validated['payment_method_id']);

            if (! PaymentMethod::requiresReview($method->type)) {
                throw ValidationException::withMessages([
                    'payment_method_id' => ['Card top-ups settle instantly. Use the card top-up flow.'],
                ]);
            }
        }

        if (! empty($validated['provider'])) {
            $account = $this->providerAccount((string) $validated['provider']);

            if ($account === null) {
                throw ValidationException::withMessages([
                    'provider' => ['This transfer provider is not configured for deposits.'],
                ]);
            }
        }

        $payment = $wallet->submitManualTopUp(
            $user,
            $method,
            (int) $validated['amount'],
            $receipts->store($request->file('receipt')),
            [
                'channel' => $method?->type ?? ($account['type'] ?? null),
                'provider' => $account['provider'] ?? $method?->label(),
                'sender_name' => $validated['sender_name'] ?? null,
                'sender_phone' => $validated['sender_phone'] ?? null,
                'transaction_reference' => $validated['transaction_reference'] ?? null,
                'paid_at' => $validated['paid_at'] ?? null,
            ],
        );

        return response()->json([
            'wallet' => $wallet->summary($user),
            'deposit' => $this->depositPayload($payment, $request),
            'pending' => true,
        ], 202);
    }

    public function showDeposit(Request $request, Payment $payment): JsonResponse
    {
        $this->authorizeDeposit($request, $payment);

        return response()->json([
            'deposit' => $this->depositPayload($payment->loadMissing('paymentMethod'), $request),
            'instructions' => array_values((array) config('atutu.payments.receive_accounts', [])),
        ]);
    }

    public function cancelDeposit(
        Request $request,
        Payment $payment,
        WalletService $wallet,
    ): JsonResponse {
        $this->authorizeDeposit($request, $payment);

        $cancelled = $wallet->cancelTopUp($request->user(), $payment);

        return response()->json([
            'wallet' => $wallet->summary($request->user()),
            'deposit' => $this->depositPayload($cancelled->loadMissing('paymentMethod'), $request),
        ]);
    }

    public function depositReceipt(
        Request $request,
        Payment $payment,
        PaymentReceiptStorage $receipts,
    ) {
        $this->authorizeDeposit($request, $payment);

        $response = $receipts->response($payment->receipt_path);

        abort_if($response === null, 404);

        return $response;
    }

    public function withdrawals(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'status' => ['nullable', 'in:pending,succeeded,failed,cancelled'],
        ]);

        $limit = (int) ($validated['limit'] ?? 30);

        $query = WalletWithdrawal::query()
            ->with('paymentMethod')
            ->where('user_id', $request->user()->id)
            ->latest('id');

        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }

        if (isset($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        $withdrawals = $query->limit($limit + 1)->get();
        $hasMore = $withdrawals->count() > $limit;

        return response()->json([
            'data' => $withdrawals
                ->take($limit)
                ->map(fn (WalletWithdrawal $withdrawal) => (new WalletWithdrawalResource($withdrawal))->resolve($request))
                ->values()
                ->all(),
            'has_more' => $hasMore,
        ]);
    }

    public function withdrawalQuote(Request $request, WalletService $wallet): JsonResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'payment_method_id' => ['required', 'integer', 'exists:payment_methods,id'],
        ]);

        $method = PaymentMethod::query()
            ->where('user_id', $request->user()->id)
            ->where('status', PaymentMethod::STATUS_ACTIVE)
            ->findOrFail((int) $validated['payment_method_id']);

        return response()->json([
            'quote' => $wallet->withdrawalQuote($request->user(), $method, (int) $validated['amount']),
        ]);
    }

    public function showWithdrawal(Request $request, WalletWithdrawal $withdrawal): JsonResponse
    {
        if ($withdrawal->user_id !== $request->user()->id) {
            abort(404);
        }

        return response()->json([
            'withdrawal' => (new WalletWithdrawalResource($withdrawal->loadMissing('paymentMethod')))->resolve($request),
        ]);
    }

    public function cancelWithdrawal(
        Request $request,
        WalletWithdrawal $withdrawal,
        WalletService $wallet,
    ): JsonResponse {
        $cancelled = $wallet->cancelWithdrawal($request->user(), $withdrawal);

        return response()->json([
            'wallet' => $wallet->summary($request->user()),
            'withdrawal' => (new WalletWithdrawalResource($cancelled->loadMissing('paymentMethod')))->resolve($request),
        ]);
    }

    public function resolveQr(
        Request $request,
        WalletPayCodeService $codes,
        WalletTransferService $transfers,
        WalletService $wallet,
    ): JsonResponse {
        $validated = $request->validate([
            'payload' => ['required', 'string', 'max:4096'],
        ]);

        $payload = trim($validated['payload']);
        $sender = $request->user();

        if (str_starts_with($payload, 'atutu://pay/') || str_contains($payload, 't=')) {
            $user = $codes->resolve($payload);
        } else {
            $user = $transfers->resolveRecipient($sender, $payload);
        }

        return response()->json([
            'user' => (new UserResource($user))->resolve($request),
            'wallet_number' => $wallet->accountNumber($user),
            'is_self' => $user->id === $sender->id,
        ]);
    }

    public function topUp(
        Request $request,
        WalletService $wallet,
        PaymentReceiptStorage $receipts,
        WalletTransactionPresenter $presenter,
    ): JsonResponse {
        $validated = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'payment_method_id' => ['required', 'integer', 'exists:payment_methods,id'],
            'receipt' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
        ]);

        $user = $request->user();

        $method = PaymentMethod::query()
            ->where('user_id', $user->id)
            ->where('status', PaymentMethod::STATUS_ACTIVE)
            ->findOrFail($validated['payment_method_id']);

        if (PaymentMethod::requiresReview($method->type)) {
            $request->validate([
                'receipt' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            ]);

            $payment = $wallet->submitManualTopUp(
                $user,
                $method,
                (int) $validated['amount'],
                $receipts->store($request->file('receipt')),
            );

            return response()->json([
                'wallet' => $wallet->summary($user),
                'payment' => (new PaymentResource($payment))->resolve($request),
                'transaction' => null,
                'pending' => true,
            ], 202);
        }

        [$payment, $transaction] = $wallet->topUp($user, $method, (int) $validated['amount']);

        return response()->json([
            'wallet' => $wallet->summary($user),
            'payment' => (new PaymentResource($payment))->resolve($request),
            'transaction' => $presenter->present($transaction),
            'pending' => false,
        ], 201);
    }

    public function topUpWithWave(
        Request $request,
        WalletService $wallet,
        HostedPaymentService $hosted,
    ): JsonResponse {
        $validated = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
        ]);

        [$payment, $redirectUrl] = $hosted->startWalletTopUp(
            $request->user(),
            (int) $validated['amount'],
        );

        return response()->json([
            'wallet' => $wallet->summary($request->user()),
            'payment' => (new PaymentResource($payment))->resolve($request),
            'redirect_url' => $redirectUrl,
            'pending' => true,
            'mode' => $hosted->mode(),
        ], 202);
    }

    public function topUpInfo(): JsonResponse
    {
        return response()->json([
            'currency' => (string) config('atutu.payments.currency', 'ATT'),
            'min_amount' => (int) config('atutu.payments.min_topup', 1000),
            'max_amount' => (int) config('atutu.payments.max_topup', 5000000),
            'accounts' => array_values((array) config('atutu.payments.receive_accounts', [])),
        ]);
    }

    public function pending(Request $request, WalletService $wallet): JsonResponse
    {
        $user = $request->user();

        $topUps = $user->payments()
            ->where('gateway', 'manual')
            ->where('status', Payment::STATUS_PENDING)
            ->with('paymentMethod')
            ->latest('id')
            ->get();

        $withdrawals = WalletWithdrawal::query()
            ->where('user_id', $user->id)
            ->where('status', WalletWithdrawal::STATUS_PENDING)
            ->with('paymentMethod')
            ->latest('id')
            ->get();

        return response()->json([
            'wallet' => $wallet->summary($user),
            'top_ups' => $topUps
                ->map(fn ($payment) => (new PaymentResource($payment))->resolve($request))
                ->all(),
            'withdrawals' => $withdrawals
                ->map(fn ($withdrawal) => (new WalletWithdrawalResource($withdrawal))->resolve($request))
                ->all(),
        ]);
    }

    public function withdraw(
        Request $request,
        WalletService $wallet,
        WalletSecurityService $security,
        WalletTransactionPresenter $presenter,
    ): JsonResponse {
        $validated = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'payment_method_id' => ['required', 'integer', 'exists:payment_methods,id'],
            'pin' => ['nullable', 'digits_between:4,6'],
        ]);

        $user = $request->user();
        $security->verify($user, $validated['pin'] ?? null);

        $method = PaymentMethod::query()
            ->where('user_id', $user->id)
            ->where('status', PaymentMethod::STATUS_ACTIVE)
            ->findOrFail($validated['payment_method_id']);

        [$withdrawal, $transaction] = $wallet->withdraw($user, $method, (int) $validated['amount']);

        return response()->json([
            'wallet' => $wallet->summary($user),
            'withdrawal' => (new WalletWithdrawalResource($withdrawal->loadMissing('paymentMethod')))->resolve($request),
            'transaction' => $presenter->present($transaction),
        ], 201);
    }

    public function payCode(
        Request $request,
        WalletPayCodeService $codes,
        WalletService $wallet,
    ): JsonResponse {
        $user = $request->user();

        return response()->json($codes->issue($user) + [
            'user' => (new UserResource($user))->resolve($request),
            'wallet_number' => $wallet->accountNumber($user),
        ]);
    }

    public function resolvePayCode(
        Request $request,
        WalletPayCodeService $codes,
        WalletService $wallet,
    ): JsonResponse {
        $validated = $request->validate([
            'token' => ['required_without:code', 'nullable', 'string', 'max:4096'],
            'code' => ['required_without:token', 'nullable', 'string', 'max:4096'],
        ]);

        $user = $codes->resolve((string) ($validated['token'] ?? $validated['code']));

        return response()->json([
            'user' => (new UserResource($user))->resolve($request),
            'wallet_number' => $wallet->accountNumber($user),
        ]);
    }

    public function pay(
        Request $request,
        WalletPayCodeService $codes,
        WalletTransferService $transfers,
        WalletService $wallet,
        WalletSecurityService $security,
    ): JsonResponse {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:4096'],
            'amount' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:100'],
            'pin' => ['nullable', 'digits_between:4,6'],
        ]);

        $recipient = $codes->resolve($validated['token']);
        $payer = $request->user();

        if ($recipient->id === $payer->id) {
            throw ValidationException::withMessages([
                'token' => ['You cannot pay yourself.'],
            ]);
        }

        $security->verify($payer, $validated['pin'] ?? null);

        $transfer = $transfers->payWithCode(
            $payer,
            $recipient,
            (int) $validated['amount'],
            $validated['note'] ?? null,
        );

        return response()->json([
            'wallet' => $wallet->summary($payer),
            'transfer' => (new WalletTransferResource($transfer))->resolve($request),
            'fee' => (int) $transfer->fee,
        ], 201);
    }

    private function authorizeDeposit(Request $request, Payment $payment): void
    {
        if ($payment->user_id !== $request->user()->id || ! $payment->isManual()) {
            abort(404);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function providerAccount(string $provider): ?array
    {
        $needle = strtolower(trim($provider));

        foreach ((array) config('atutu.payments.receive_accounts', []) as $account) {
            $name = strtolower((string) ($account['provider'] ?? ''));
            $type = strtolower((string) ($account['type'] ?? ''));

            if ($needle === $name || $needle === $type) {
                return $account;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function depositPayload(Payment $payment, Request $request): array
    {
        return (new PaymentResource($payment))->resolve($request) + [
            'receipt_url' => $payment->receipt_path === null
                ? null
                : '/api/v1/wallet/deposits/'.$payment->id.'/receipt',
            'metadata' => $payment->metadata,
        ];
    }

    private function filterByReferenceStatus($query, string $status): void
    {
        $query->where(function ($builder) use ($status): void {
            $builder
                ->where(function ($inner) use ($status): void {
                    $inner->where('reference_type', WalletTransfer::class)
                        ->whereIn('reference_id', WalletTransfer::query()
                            ->where('status', $status)
                            ->select('id'));
                })
                ->orWhere(function ($inner) use ($status): void {
                    $inner->where('reference_type', WalletWithdrawal::class)
                        ->whereIn('reference_id', WalletWithdrawal::query()
                            ->where('status', $status)
                            ->select('id'));
                })
                ->orWhere(function ($inner) use ($status): void {
                    $inner->where('reference_type', Payment::class)
                        ->whereIn('reference_id', Payment::query()
                            ->where('status', $status)
                            ->select('id'));
                })
                ->orWhere(function ($inner) use ($status): void {
                    $inner->where('reference_type', BillPayment::class)
                        ->whereIn('reference_id', BillPayment::query()
                            ->where('status', $status)
                            ->select('id'));
                })
                ->orWhere(function ($inner) use ($status): void {
                    $inner->where('reference_type', RedPacket::class)
                        ->whereIn('reference_id', RedPacket::query()
                            ->where('status', $status)
                            ->select('id'));
                });
        });
    }

    private function filterBySearch($query, string $term): void
    {
        $like = '%'.$term.'%';

        $query->where(function ($builder) use ($term, $like): void {
            $builder->where('description', 'like', $like)
                ->orWhere(function ($inner) use ($like): void {
                    $inner->where('reference_type', WalletTransfer::class)
                        ->whereIn('reference_id', WalletTransfer::query()
                            ->where('number', 'like', $like)
                            ->select('id'));
                })
                ->orWhere(function ($inner) use ($like): void {
                    $inner->where('reference_type', WalletWithdrawal::class)
                        ->whereIn('reference_id', WalletWithdrawal::query()
                            ->where('number', 'like', $like)
                            ->select('id'));
                })
                ->orWhere(function ($inner) use ($like): void {
                    $inner->where('reference_type', Payment::class)
                        ->whereIn('reference_id', Payment::query()
                            ->where('reference', 'like', $like)
                            ->select('id'));
                })
                ->orWhere(function ($inner) use ($like): void {
                    $inner->where('reference_type', BillPayment::class)
                        ->whereIn('reference_id', BillPayment::query()
                            ->where('reference', 'like', $like)
                            ->select('id'));
                })
                ->orWhere(function ($inner) use ($like): void {
                    $inner->where('reference_type', RedPacket::class)
                        ->whereIn('reference_id', RedPacket::query()
                            ->where('number', 'like', $like)
                            ->select('id'));
                });

            if (ctype_digit($term)) {
                $builder->orWhere('id', (int) $term);
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function receiptPayload(WalletTransaction $transaction): array
    {
        $reference = $transaction->reference;
        $payload = [
            'issued_at' => optional($transaction->created_at)->toIso8601String(),
            'reference' => null,
            'status' => null,
            'kind' => $transaction->reason,
            'amount' => (int) $transaction->amount,
            'fee' => 0,
            'net_amount' => (int) $transaction->amount,
            'party' => null,
            'payment_method' => null,
        ];

        if ($reference instanceof WalletTransfer) {
            $reference->loadMissing(['sender', 'recipient']);

            $payload = array_merge($payload, [
                'reference' => $reference->number,
                'status' => $reference->status,
                'kind' => 'transfer',
                'fee' => (int) $reference->fee,
                'net_amount' => (int) $reference->amount,
                'party' => $transaction->user_id === $reference->sender_id
                    ? $reference->recipient?->displayName()
                    : $reference->sender?->displayName(),
            ]);
        } elseif ($reference instanceof WalletWithdrawal) {
            $reference->loadMissing('paymentMethod');

            $payload = array_merge($payload, [
                'reference' => $reference->number,
                'status' => $reference->status,
                'kind' => 'withdrawal',
                'fee' => (int) $reference->fee,
                'net_amount' => (int) ($reference->net_amount ?? $reference->amount),
                'payment_method' => $reference->paymentMethod?->label(),
            ]);
        } elseif ($reference instanceof Payment) {
            $reference->loadMissing('paymentMethod');

            $payload = array_merge($payload, [
                'reference' => $reference->reference,
                'status' => $reference->status,
                'kind' => 'deposit',
                'payment_method' => $reference->paymentMethod?->label()
                    ?? ($reference->metadata['provider'] ?? $reference->gateway),
            ]);
        } elseif ($reference instanceof RedPacket) {
            $reference->loadMissing('sender');

            $payload = array_merge($payload, [
                'reference' => $reference->number,
                'status' => $reference->status,
                'kind' => 'red_packet',
                'party' => $transaction->user_id === $reference->sender_id
                    ? null
                    : $reference->sender?->displayName(),
            ]);
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function transactionPayload(WalletTransaction $transaction): array
    {
        $reference = $transaction->reference;
        $counterparty = null;
        $referenceNumber = null;

        if ($reference instanceof WalletTransfer) {
            $referenceNumber = $reference->number;
            $counterparty = $transaction->user_id === $reference->sender_id
                ? $reference->recipient?->displayName()
                : $reference->sender?->displayName();
        } elseif ($reference instanceof RedPacket) {
            $referenceNumber = $reference->number;

            if ($transaction->user_id !== $reference->sender_id) {
                $counterparty = $reference->sender?->displayName();
            }
        } elseif ($reference instanceof WalletWithdrawal) {
            $referenceNumber = $reference->number;
        } elseif ($reference instanceof BillPayment) {
            $referenceNumber = $reference->reference;
            $counterparty = $reference->provider?->name;
        }

        return [
            'id' => $transaction->id,
            'type' => $transaction->type,
            'reason' => $transaction->reason,
            'amount' => $transaction->amount,
            'balance_after' => $transaction->balance_after,
            'description' => $transaction->description,
            'counterparty' => $counterparty,
            'reference_number' => $referenceNumber,
            'reference_type' => $transaction->reference_type === null
                ? null
                : class_basename($transaction->reference_type),
            'reference_id' => $transaction->reference_id,
            'created_at' => optional($transaction->created_at)->toIso8601String(),
        ];
    }
}
