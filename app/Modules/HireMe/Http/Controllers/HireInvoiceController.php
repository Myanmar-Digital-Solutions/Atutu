<?php

namespace App\Modules\HireMe\Http\Controllers;

use App\Modules\HireMe\Http\Resources\HireInvoiceResource;
use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\HireMe\Services\HireSettlementService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class HireInvoiceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'role' => ['nullable', Rule::in(['customer', 'professional'])],
            'status' => ['nullable', Rule::in(HireInvoice::STATUSES)],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = HireInvoice::query()
            ->with(['serviceRequest', 'customer', 'professional', 'payment', 'review', 'sessions']);

        $role = $validated['role'] ?? null;

        if ($role === 'professional') {
            $query->where('professional_id', $request->user()->id);
        } elseif ($role === 'customer') {
            $query->where('customer_id', $request->user()->id);
        } else {
            $query->where(fn ($query) => $query
                ->where('customer_id', $request->user()->id)
                ->orWhere('professional_id', $request->user()->id));
        }

        if (isset($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }

        $limit = (int) ($validated['limit'] ?? config('atutu.hire_me.list_limit', 40));

        $invoices = $query->latest('id')->limit($limit)->get();

        return response()->json([
            'data' => $invoices
                ->map(fn (HireInvoice $invoice) => (new HireInvoiceResource($invoice))->resolve($request))
                ->values()
                ->all(),
            'meta' => [
                'role' => $role ?? 'all',
                'next_before_id' => $invoices->count() === $limit ? $invoices->last()->id : null,
            ],
        ]);
    }

    public function show(Request $request, HireInvoice $invoice): JsonResponse
    {
        $viewer = $request->user();

        abort_if(
            $invoice->customer_id !== $viewer->id && $invoice->professional_id !== $viewer->id,
            403,
        );

        $invoice->load(['serviceRequest', 'customer', 'professional', 'payment', 'review', 'sessions']);

        return response()->json([
            'data' => (new HireInvoiceResource($invoice))->resolve($request),
        ]);
    }

    public function pay(Request $request, HireInvoice $invoice, HireSettlementService $service): JsonResponse
    {
        $validated = $request->validate([
            'channel' => ['required', 'string', Rule::in((array) config('atutu.hire_me.payment_channels', ['cash', 'kpay', 'wave_money', 'wallet']))],
            'channel_reference' => ['nullable', 'string', 'max:100'],
            'receipt_path' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $result = $service->markPaymentSent($request->user(), $invoice, $validated);
        $invoice = $result['invoice']->refresh()->load(['serviceRequest', 'customer', 'professional', 'payment', 'review', 'sessions']);

        return response()->json([
            'data' => (new HireInvoiceResource($invoice))->resolve($request),
            'meta' => [
                'wallet' => $result['wallet'] ?? null,
            ],
        ]);
    }

    public function updatePayment(Request $request, HireInvoice $invoice, HireSettlementService $service): JsonResponse
    {
        $validated = $request->validate([
            'channel' => ['nullable', 'string', Rule::in((array) config('atutu.hire_me.payment_channels', ['cash', 'kpay', 'wave_money', 'wallet']))],
            'channel_reference' => ['nullable', 'string', 'max:100'],
            'receipt_path' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $result = $service->updatePayment($request->user(), $invoice, $validated);
        $invoice = $result['invoice']->refresh()->load(['serviceRequest', 'customer', 'professional', 'payment', 'review', 'sessions']);

        return response()->json([
            'data' => (new HireInvoiceResource($invoice))->resolve($request),
        ]);
    }

    public function confirm(Request $request, HireInvoice $invoice, HireSettlementService $service): JsonResponse
    {
        $result = $service->confirmReceived($request->user(), $invoice);
        $invoice = $result['invoice']->refresh()->load(['serviceRequest', 'customer', 'professional', 'payment', 'review', 'sessions']);

        return response()->json([
            'data' => (new HireInvoiceResource($invoice))->resolve($request),
            'meta' => [
                'settlement' => $result['settlement'],
                'request' => $result['request'] === null ? null : [
                    'id' => $result['request']->id,
                    'status' => $result['request']->status,
                    'payment_status' => $result['request']->payment_status,
                    'rating_due' => (bool) $result['request']->rating_due,
                ],
            ],
        ]);
    }

    public function dispute(Request $request, HireInvoice $invoice, HireSettlementService $service): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'evidence' => ['nullable', 'array', 'max:6'],
            'evidence.*' => ['string', 'max:2048'],
        ]);

        $invoice = $service->dispute($request->user(), $invoice, $validated);
        $invoice->load(['serviceRequest', 'customer', 'professional', 'payment', 'review', 'sessions']);

        return response()->json([
            'data' => (new HireInvoiceResource($invoice))->resolve($request),
        ]);
    }

    public function void(Request $request, HireInvoice $invoice, HireSettlementService $service): JsonResponse
    {
        abort_unless($request->user()->isAdmin(), 403, 'admin_only');

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $invoice = $service->voidInvoice($request->user(), $invoice, $validated['reason']);
        $invoice->load(['serviceRequest', 'customer', 'professional', 'payment', 'review', 'sessions']);

        return response()->json([
            'data' => (new HireInvoiceResource($invoice))->resolve($request),
        ]);
    }
}
