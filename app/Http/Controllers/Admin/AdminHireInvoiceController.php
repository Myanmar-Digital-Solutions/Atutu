<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\HireMe\Models\HireRequestEvent;
use App\Modules\HireMe\Services\HireAdminMetrics;
use App\Modules\HireMe\Services\HireSettlementService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class AdminHireInvoiceController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $coverage = (string) $request->query('coverage', '');

        $invoices = $this->query($request)
            ->with(['serviceRequest', 'customer', 'professional', 'payment'])
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $metrics = app(HireAdminMetrics::class);

        return view('admin.hireme.invoices.index', [
            'invoices' => $invoices,
            'stats' => $metrics->overview(),
            'coverage' => $coverage,
            'status' => (string) $request->query('status', ''),
            'search' => trim((string) $request->query('q', '')),
        ]);
    }

    public function disputes(Request $request): View
    {
        $invoices = HireInvoice::query()
            ->with(['serviceRequest.customer', 'serviceRequest.professional', 'customer', 'professional', 'payment'])
            ->where(function (Builder $query): void {
                $query->where('status', HireInvoice::STATUS_DISPUTED)
                    ->orWhere(function (Builder $query): void {
                        $query->whereNotNull('disputed_at')
                            ->whereIn('status', [HireInvoice::STATUS_DISPUTED, HireInvoice::STATUS_PAID]);
                    });
            })
            ->latest('disputed_at')
            ->paginate(100)
            ->withQueryString();

        $metrics = app(HireAdminMetrics::class);
        $overview = $metrics->overview();

        return view('admin.hireme.disputes', [
            'invoices' => $invoices,
            'stats' => $overview,
            'disputedTotal' => (int) HireInvoice::query()
                ->where('status', HireInvoice::STATUS_DISPUTED)
                ->sum('total'),
            'resolvedCount' => HireInvoice::query()
                ->whereNotNull('disputed_at')
                ->whereIn('status', [HireInvoice::STATUS_PAID, HireInvoice::STATUS_VOID])
                ->count(),
        ]);
    }

    public function show(HireInvoice $invoice): View
    {
        $invoice->load([
            'serviceRequest.customer',
            'serviceRequest.professional',
            'serviceRequest.profile.user',
            'customer',
            'professional',
            'payment',
            'sessions.professional',
            'review.customer',
            'review.hiddenBy',
        ]);

        $events = $this->invoiceEvents($invoice);

        return view('admin.hireme.invoices.show', [
            'invoice' => $invoice,
            'events' => $events,
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $rows = $this->query($request)
            ->with(['serviceRequest', 'customer', 'professional'])
            ->latest('id')
            ->limit(5000)
            ->cursor()
            ->map(fn (HireInvoice $invoice): array => [
                $invoice->number,
                $invoice->serviceRequest?->code,
                $invoice->status,
                $invoice->commission_status,
                (int) $invoice->subtotal,
                (int) $invoice->platform_fee,
                (int) $invoice->total,
                (int) $invoice->professional_payout,
                $invoice->currency,
                $invoice->commission_bps,
                $invoice->payment_channel,
                $invoice->customer?->displayName(),
                $invoice->professional?->displayName(),
                optional($invoice->issued_at)->toDateTimeString(),
                optional($invoice->due_at)->toDateTimeString(),
                optional($invoice->paid_at)->toDateTimeString(),
                optional($invoice->voided_at)->toDateTimeString(),
            ]);

        return $this->csvDownload('hireme-invoices-'.now()->format('Ymd-His').'.csv', [
            'Invoice',
            'Request',
            'Status',
            'Commission status',
            'Subtotal',
            'Platform fee',
            'Total',
            'Professional payout',
            'Currency',
            'Commission bps',
            'Payment channel',
            'Customer',
            'Professional',
            'Issued at',
            'Due at',
            'Paid at',
            'Voided at',
        ], $rows);
    }

    public function settle(Request $request, HireInvoice $invoice, HireSettlementService $settlements, AuditLogger $audit): RedirectResponse
    {
        try {
            $result = $settlements->adminSettle($request->user(), $invoice);
        } catch (HttpExceptionInterface $exception) {
            return $this->failedState($exception, 'release');
        }

        $audit->log('admin.hire_invoice_settled', $request->user(), $invoice, [
            'invoice' => $invoice->number,
            'settlement' => $result['settlement'],
        ]);

        return back()->with('status', 'Invoice '.$invoice->number.' settled and the professional payout recorded.');
    }

    public function refund(Request $request, HireInvoice $invoice, HireSettlementService $settlements, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        try {
            $settlements->adminRefund($request->user(), $invoice, $validated['reason']);
        } catch (HttpExceptionInterface $exception) {
            return $this->failedState($exception, 'refund');
        }

        $audit->log('admin.hire_invoice_refunded', $request->user(), $invoice, [
            'invoice' => $invoice->number,
            'reason' => $validated['reason'],
        ]);

        return back()->with('status', 'Invoice '.$invoice->number.' refunded and related sessions cancelled.');
    }

    public function rework(Request $request, HireInvoice $invoice, HireSettlementService $settlements, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        try {
            $settlements->adminRework($request->user(), $invoice, $validated['reason']);
        } catch (HttpExceptionInterface $exception) {
            return $this->failedState($exception, 'rework');
        }

        $audit->log('admin.hire_invoice_rework_ordered', $request->user(), $invoice, [
            'invoice' => $invoice->number,
            'reason' => $validated['reason'],
        ]);

        return back()->with('status', 'Invoice '.$invoice->number.' reopened for rework.');
    }

    public function void(Request $request, HireInvoice $invoice, HireSettlementService $settlements, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        try {
            $settlements->adminVoid($request->user(), $invoice, $validated['reason']);
        } catch (HttpExceptionInterface $exception) {
            return $this->failedState($exception, 'void');
        }

        $audit->log('admin.hire_invoice_voided', $request->user(), $invoice, [
            'invoice' => $invoice->number,
            'reason' => $validated['reason'],
        ]);

        return back()->with('status', 'Invoice '.$invoice->number.' voided.');
    }

    /**
     * @return Collection<int, HireRequestEvent>
     */
    private function invoiceEvents(HireInvoice $invoice): Collection
    {
        $serviceRequest = $invoice->serviceRequest;

        if ($serviceRequest === null) {
            return collect();
        }

        return $serviceRequest->events()
            ->with('actor')
            ->where('type', 'like', 'invoice.%')
            ->latest('id')
            ->limit(200)
            ->get()
            ->filter(fn ($event): bool => (int) data_get($event->metadata, 'invoice_id') === (int) $invoice->id)
            ->values();
    }

    private function failedState(Throwable $exception, string $action): RedirectResponse
    {
        $verbs = [
            'release' => 'settled',
            'refund' => 'refunded',
            'rework' => 'reopened for rework',
            'void' => 'voided',
        ];

        $message = $exception instanceof HttpExceptionInterface && $exception->getStatusCode() === 409
            ? 'This invoice changed while you were reviewing it. Refresh the page and try again.'
            : 'The invoice could not be '.($verbs[$action] ?? 'updated').'. Check the current state and try again.';

        return back()->withErrors(['invoice' => $message]);
    }

    private function query(Request $request): Builder
    {
        $status = (string) $request->query('status', '');
        $coverage = (string) $request->query('coverage', '');
        $search = trim((string) $request->query('q', ''));

        return $this->applyDateRange(
            HireInvoice::query()
                ->when(in_array($status, HireInvoice::STATUSES, true), fn (Builder $query) => $query->where('status', $status))
                ->when($coverage === 'open', fn (Builder $query) => $query->open())
                ->when($coverage === 'overdue', fn (Builder $query) => $query->overdue())
                ->when($coverage === 'disputed', fn (Builder $query) => $query->where('status', HireInvoice::STATUS_DISPUTED))
                ->when($coverage === 'commission_pending', fn (Builder $query) => $query->commissionPending())
                ->when($coverage === 'paid', fn (Builder $query) => $query->where('status', HireInvoice::STATUS_PAID))
                ->when($coverage === 'void', fn (Builder $query) => $query->where('status', HireInvoice::STATUS_VOID))
                ->when($search !== '', function (Builder $query) use ($search): void {
                    $query->where(function (Builder $query) use ($search): void {
                        $query->where('number', 'like', '%'.$search.'%')
                            ->orWhereHas('serviceRequest', fn (Builder $request) => $request
                                ->where('code', 'like', '%'.$search.'%')
                                ->orWhere('title', 'like', '%'.$search.'%'))
                            ->orWhereHas('customer', fn (Builder $user) => $user
                                ->where('name', 'like', '%'.$search.'%')
                                ->orWhere('phone', 'like', '%'.$search.'%'))
                            ->orWhereHas('professional', fn (Builder $user) => $user
                                ->where('name', 'like', '%'.$search.'%')
                                ->orWhere('phone', 'like', '%'.$search.'%'));
                    });
                }),
            $request,
        );
    }
}
