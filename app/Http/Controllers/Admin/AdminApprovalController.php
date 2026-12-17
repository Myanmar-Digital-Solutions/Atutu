<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Jobs\Models\Gig;
use App\Modules\Jobs\Models\GigApplication;
use App\Modules\Jobs\Services\GigBoardService;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Payments\Support\PaymentReceiptStorage;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\ResellerEarning;
use App\Modules\Shop\Models\ResellerProgram;
use App\Modules\Shop\Services\ResellerService;
use App\Modules\Wallet\Models\WalletWithdrawal;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminApprovalController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $tab = (string) $request->query('tab', 'overview');

        if (! in_array($tab, ['overview', 'topups', 'methods', 'withdrawals', 'programs', 'commissions', 'gigs', 'gig_holds'], true)) {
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
            'programs' => ResellerProgram::query()->awaitingReview()->count(),
            'commissions' => ResellerEarning::query()->held()->count(),
            'gigs' => Gig::query()->awaitingReview()->count(),
            'gig_holds' => Gig::query()->live()->needsSettlement()->count(),
        ];

        $stats = [
            'topup_amount' => (int) Payment::query()
                ->where('gateway', 'manual')
                ->where('status', Payment::STATUS_PENDING)
                ->sum('amount'),
            'withdrawal_amount' => (int) WalletWithdrawal::query()
                ->where('status', WalletWithdrawal::STATUS_PENDING)
                ->sum('amount'),
            'commission_amount' => (int) ResellerEarning::query()
                ->held()
                ->sum('amount'),
            'gig_held_amount' => (int) Gig::query()
                ->live()
                ->needsSettlement()
                ->sum(DB::raw('escrow_amount - released_amount - refunded_amount')),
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
            'commissions' => ResellerEarning::query()
                ->held()
                ->with(['reseller:id,name', 'program.product:id,name'])
                ->oldest('id')
                ->take(5)
                ->get(),
            'gigs' => Gig::query()
                ->awaitingReview()
                ->with('poster:id,name')
                ->oldest('id')
                ->take(5)
                ->get(),
        ] : null;

        $items = $tab === 'overview' ? null : match ($tab) {
            'gigs' => Gig::query()
                ->awaitingReview()
                ->with('poster:id,name,username')
                ->when($search !== '', fn ($query) => $query->whereHas(
                    'poster',
                    fn ($users) => $users->matchingSearch($search),
                ))
                ->oldest('id')
                ->paginate(100)
                ->withQueryString(),
            'gig_holds' => Gig::query()
                ->live()
                ->needsSettlement()
                ->with(['poster:id,name,username'])
                ->withCount(['applications as waiting_count' => fn ($query) => $query->whereIn('status', [GigApplication::STATUS_ACCEPTED, GigApplication::STATUS_DONE])])
                ->when($search !== '', fn ($query) => $query->whereHas(
                    'poster',
                    fn ($users) => $users->matchingSearch($search),
                ))
                ->orderBy('duty_on')
                ->paginate(100)
                ->withQueryString(),
            'programs' => ResellerProgram::query()
                ->awaitingReview()
                ->withCount('links')
                ->with(['product:id,name,price,currency', 'vendor:id,name', 'creator:id,name'])
                ->when($search !== '', fn ($query) => $query->whereHas(
                    'vendor',
                    fn ($vendors) => $vendors->where('name', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%'),
                ))
                ->oldest('id')
                ->paginate(100)
                ->withQueryString(),
            'commissions' => ResellerEarning::query()
                ->held()
                ->with(['reseller:id,name', 'program.product:id,name', 'order:id,number'])
                ->when($search !== '', fn ($query) => $query->whereHas(
                    'reseller',
                    fn ($users) => $users->matchingSearch($search),
                ))
                ->oldest('id')
                ->paginate(100)
                ->withQueryString(),
            'methods' => PaymentMethod::query()
                ->where('status', PaymentMethod::STATUS_PENDING_REVIEW)
                ->with(['user', 'reviewer'])
                ->when($search !== '', fn ($query) => $query->whereHas(
                    'user',
                    fn ($users) => $users->matchingSearch($search),
                ))
                ->latest('id')
                ->paginate(100)
                ->withQueryString(),
            'withdrawals' => WalletWithdrawal::query()
                ->where('status', WalletWithdrawal::STATUS_PENDING)
                ->with(['user', 'paymentMethod'])
                ->when($search !== '', fn ($query) => $query->whereHas(
                    'user',
                    fn ($users) => $users->matchingSearch($search),
                ))
                ->latest('id')
                ->paginate(100)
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
                ->paginate(100)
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

    public function approveProgram(
        Request $request,
        ResellerProgram $program,
        ResellerService $resellers,
        AuditLogger $audit,
    ): RedirectResponse {
        try {
            $resellers->review($program, true, $request->user(), $request->input('note'));
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        $audit->log('admin.reseller_program_approved', $request->user(), $program, [
            'vendor_id' => $program->vendor_id,
            'product_id' => $program->product_id,
            'commission_bps' => $program->commission_bps,
        ]);

        return back()->with('status', 'Programme approved — the product is in the reseller catalogue.');
    }

    public function rejectProgram(
        Request $request,
        ResellerProgram $program,
        ResellerService $resellers,
        AuditLogger $audit,
    ): RedirectResponse {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        try {
            $resellers->review($program, false, $request->user(), $validated['reason']);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        $audit->log('admin.reseller_program_rejected', $request->user(), $program, [
            'vendor_id' => $program->vendor_id,
            'product_id' => $program->product_id,
            'reason' => $validated['reason'],
        ]);

        return back()->with('status', 'Programme sent back to the shop.');
    }

    /**
     * A commission past the member's monthly cap waits here. Releasing it is a
     * person's call, so `released_by` records whose.
     */
    public function releaseCommission(
        Request $request,
        ResellerEarning $earning,
        ResellerService $resellers,
        AuditLogger $audit,
    ): RedirectResponse {
        try {
            $resellers->release($earning, $request->user());
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        $audit->log('admin.reseller_commission_released', $request->user(), $earning, [
            'user_id' => $earning->user_id,
            'amount' => $earning->amount,
            'order_id' => $earning->order_id,
        ]);

        return back()->with('status', 'Commission paid to the member.');
    }

    public function voidCommission(
        Request $request,
        ResellerEarning $earning,
        ResellerService $resellers,
        AuditLogger $audit,
    ): RedirectResponse {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        try {
            $resellers->void($earning, $request->user(), $validated['reason']);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        $audit->log('admin.reseller_commission_voided', $request->user(), $earning, [
            'user_id' => $earning->user_id,
            'amount' => $earning->amount,
            'reason' => $validated['reason'],
        ]);

        return back()->with('status', 'Commission declined and the shop keeps it.');
    }

    /**
     * A held gig already has its wage bill in escrow — approving only opens the
     * board entry, so nobody can be asked to work a job the money has not been
     * taken for.
     */
    public function approveGig(
        Request $request,
        Gig $gig,
        GigBoardService $gigs,
        AuditLogger $audit,
    ): RedirectResponse {
        try {
            $gigs->approve($gig, $request->user());
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        $audit->log('admin.gig_approved', $request->user(), $gig, [
            'poster_user_id' => $gig->poster_user_id,
            'escrow_amount' => $gig->escrow_amount,
        ]);

        return back()->with('status', 'Gig is on the board.');
    }

    public function rejectGig(
        Request $request,
        Gig $gig,
        GigBoardService $gigs,
        AuditLogger $audit,
    ): RedirectResponse {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        try {
            $gigs->reject($gig, $request->user(), $validated['reason']);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        $gig->refresh();

        $audit->log('admin.gig_rejected', $request->user(), $gig, [
            'poster_user_id' => $gig->poster_user_id,
            'refunded_amount' => $gig->refunded_amount,
            'reason' => $validated['reason'],
        ]);

        return back()->with('status', 'Gig sent back and the held wage returned to the poster.');
    }

    /**
     * A job whose day has passed with money still held: finished work is paid,
     * the rest goes back to the poster and the hold is emptied.
     */
    public function settleGig(
        Request $request,
        Gig $gig,
        GigBoardService $gigs,
        AuditLogger $audit,
    ): RedirectResponse {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        try {
            $gigs->close($gig, $validated['reason'], (int) $request->user()->id);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        $gig->refresh();

        $audit->log('admin.gig_settled', $request->user(), $gig, [
            'poster_user_id' => $gig->poster_user_id,
            'released_amount' => $gig->released_amount,
            'refunded_amount' => $gig->refunded_amount,
            'reason' => $validated['reason'],
        ]);

        return back()->with('status', 'Hold settled — workers paid, the rest returned.');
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
