<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Payments\Support\PaymentReceiptStorage;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Wallet\Models\WalletWithdrawal;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminApprovalController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $tab = (string) $request->query('tab', 'overview');

        if (! in_array($tab, ['overview', 'topups', 'methods', 'withdrawals'], true)) {
            $tab = 'overview';
        }

        $search = trim((string) $request->query('q'));

        $counts = [
            'topups' => Payment::query()
                ->where('gateway', 'manual')
                ->where('status', Payment::STATUS_PENDING)
                ->count(),
            'methods' => PaymentMethod::query()
                ->where('status', PaymentMethod::STATUS_PENDING_REVIEW)
                ->count(),
            'withdrawals' => WalletWithdrawal::query()
                ->where('status', WalletWithdrawal::STATUS_PENDING)
                ->count(),
        ];

        $stats = [
            'topup_amount' => (int) Payment::query()
                ->where('gateway', 'manual')
                ->where('status', Payment::STATUS_PENDING)
                ->sum('amount'),
            'withdrawal_amount' => (int) WalletWithdrawal::query()
                ->where('status', WalletWithdrawal::STATUS_PENDING)
                ->sum('amount'),
            'reviewed_today' => Payment::query()
                ->whereNotNull('reviewed_at')
                ->where('reviewed_at', '>=', now()->startOfDay())
                ->count(),
        ];

        $queues = $tab === 'overview' ? [
            'topups' => Payment::query()
                ->where('gateway', 'manual')
                ->where('status', Payment::STATUS_PENDING)
                ->with('user')
                ->oldest('id')
                ->take(5)
                ->get(),
            'methods' => PaymentMethod::query()
                ->where('status', PaymentMethod::STATUS_PENDING_REVIEW)
                ->with('user')
                ->oldest('id')
                ->take(5)
                ->get(),
            'withdrawals' => WalletWithdrawal::query()
                ->where('status', WalletWithdrawal::STATUS_PENDING)
                ->with(['user', 'paymentMethod'])
                ->oldest('id')
                ->take(5)
                ->get(),
        ] : null;

        $items = $tab === 'overview' ? null : match ($tab) {
            'methods' => PaymentMethod::query()
                ->where('status', PaymentMethod::STATUS_PENDING_REVIEW)
                ->with(['user', 'reviewer'])
                ->when($search !== '', fn ($query) => $query->whereHas(
                    'user',
                    fn ($users) => $users->matchingSearch($search),
                ))
                ->latest('id')
                ->paginate(25)
                ->withQueryString(),
            'withdrawals' => WalletWithdrawal::query()
                ->where('status', WalletWithdrawal::STATUS_PENDING)
                ->with(['user', 'paymentMethod'])
                ->when($search !== '', fn ($query) => $query->whereHas(
                    'user',
                    fn ($users) => $users->matchingSearch($search),
                ))
                ->latest('id')
                ->paginate(25)
                ->withQueryString(),
            default => Payment::query()
                ->where('gateway', 'manual')
                ->where('status', Payment::STATUS_PENDING)
                ->with(['user', 'paymentMethod'])
                ->when($search !== '', fn ($query) => $query->whereHas(
                    'user',
                    fn ($users) => $users->matchingSearch($search),
                ))
                ->latest('id')
                ->paginate(25)
                ->withQueryString(),
        };

        return view('admin.approvals.index', compact(
            'tab',
            'search',
            'counts',
            'stats',
            'items',
            'queues',
        ));
    }

    public function approveTopUp(
        Request $request,
        Payment $payment,
        WalletService $wallets,
        AuditLogger $audit,
        NotificationService $notifications,
    ): RedirectResponse {
        try {
            $wallets->approveTopUp($payment, $request->user());
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        $payment->refresh();

        $audit->log('admin.topup_approved', $request->user(), $payment, [
            'user_id' => $payment->user_id,
            'amount' => $payment->amount,
        ]);

        $notifications->notify(
            $payment->user_id,
            'wallet.topup_approved',
            'Top-up approved',
            Money::format($payment->amount, $payment->currency).' was added to your wallet.',
            ['payment_id' => $payment->id],
        );

        return back()->with('status', 'Top-up #'.$payment->id.' approved and credited.');
    }

    public function rejectTopUp(
        Request $request,
        Payment $payment,
        WalletService $wallets,
        AuditLogger $audit,
        NotificationService $notifications,
    ): RedirectResponse {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        try {
            $wallets->rejectTopUp($payment, $request->user(), $validated['reason']);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        $audit->log('admin.topup_rejected', $request->user(), $payment, [
            'user_id' => $payment->user_id,
            'amount' => $payment->amount,
            'reason' => $validated['reason'],
        ]);

        $notifications->notify(
            $payment->user_id,
            'wallet.topup_rejected',
            'Top-up rejected',
            $validated['reason'],
            ['payment_id' => $payment->id],
        );

        return back()->with('status', 'Top-up #'.$payment->id.' rejected.');
    }

    public function approveMethod(
        Request $request,
        PaymentMethod $paymentMethod,
        PaymentService $payments,
        AuditLogger $audit,
        NotificationService $notifications,
    ): RedirectResponse {
        try {
            $payments->approveMethod($paymentMethod, $request->user());
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        $audit->log('admin.payment_method_approved', $request->user(), $paymentMethod, [
            'user_id' => $paymentMethod->user_id,
            'type' => $paymentMethod->type,
        ]);

        $notifications->notify(
            $paymentMethod->user_id,
            'wallet.method_approved',
            'Payment method approved',
            $paymentMethod->label().' is ready to use for top-ups and withdrawals.',
            ['payment_method_id' => $paymentMethod->id],
        );

        return back()->with('status', 'Payment method #'.$paymentMethod->id.' approved.');
    }

    public function rejectMethod(
        Request $request,
        PaymentMethod $paymentMethod,
        PaymentService $payments,
        AuditLogger $audit,
        NotificationService $notifications,
    ): RedirectResponse {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        try {
            $payments->rejectMethod($paymentMethod, $request->user(), $validated['reason']);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        $audit->log('admin.payment_method_rejected', $request->user(), $paymentMethod, [
            'user_id' => $paymentMethod->user_id,
            'type' => $paymentMethod->type,
            'reason' => $validated['reason'],
        ]);

        $notifications->notify(
            $paymentMethod->user_id,
            'wallet.method_rejected',
            'Payment method rejected',
            $validated['reason'],
            ['payment_method_id' => $paymentMethod->id],
        );

        return back()->with('status', 'Payment method #'.$paymentMethod->id.' rejected.');
    }

    public function approveWithdrawal(
        Request $request,
        WalletWithdrawal $withdrawal,
        WalletService $wallets,
        AuditLogger $audit,
        NotificationService $notifications,
    ): RedirectResponse {
        try {
            $wallets->approveWithdrawal($withdrawal, $request->user());
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        $audit->log('admin.withdrawal_approved', $request->user(), $withdrawal, [
            'user_id' => $withdrawal->user_id,
            'amount' => $withdrawal->amount,
        ]);

        $notifications->notify(
            $withdrawal->user_id,
            'wallet.withdrawal_approved',
            'Withdrawal sent',
            Money::format($withdrawal->amount, config('atutu.wallet.currency', 'ATT')).' is on its way.',
            ['withdrawal_id' => $withdrawal->id],
        );

        return back()->with('status', 'Withdrawal '.$withdrawal->number.' approved.');
    }

    public function rejectWithdrawal(
        Request $request,
        WalletWithdrawal $withdrawal,
        WalletService $wallets,
        AuditLogger $audit,
        NotificationService $notifications,
    ): RedirectResponse {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        try {
            $wallets->rejectWithdrawal($withdrawal, $request->user(), $validated['reason']);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        $audit->log('admin.withdrawal_rejected', $request->user(), $withdrawal, [
            'user_id' => $withdrawal->user_id,
            'amount' => $withdrawal->amount,
            'reason' => $validated['reason'],
        ]);

        $notifications->notify(
            $withdrawal->user_id,
            'wallet.withdrawal_rejected',
            'Withdrawal rejected',
            $validated['reason'].' The amount was returned to your wallet.',
            ['withdrawal_id' => $withdrawal->id],
        );

        return back()->with('status', 'Withdrawal '.$withdrawal->number.' rejected and refunded.');
    }

    public function topUpReceipt(Payment $payment, PaymentReceiptStorage $receipts): StreamedResponse
    {
        abort_unless($payment->gateway === 'manual', 404);

        $response = $receipts->response($payment->receipt_path);

        abort_if($response === null, 404);

        return $response;
    }

    public function methodReceipt(
        PaymentMethod $paymentMethod,
        PaymentReceiptStorage $receipts,
    ): StreamedResponse {
        $response = $receipts->response($paymentMethod->receipt_path);

        abort_if($response === null, 404);

        return $response;
    }
}
