<?php

namespace App\Modules\Taxi\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Taxi\Services\TaxiInvoiceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\View\View;

class TaxiInvoiceController extends Controller
{
    public function share(Request $request, int $ride, TaxiInvoiceService $invoices): JsonResponse
    {
        $validated = $request->validate([
            'days' => ['nullable', 'integer', 'min:0', 'max:365'],
        ]);

        $model = TaxiRide::query()->findOrFail($ride);

        $share = $invoices->share(
            $request->user(),
            $model,
            isset($validated['days']) ? (int) $validated['days'] : null,
        );

        return response()->json(['share' => $share]);
    }

    public function revoke(Request $request, int $ride, TaxiInvoiceService $invoices): JsonResponse
    {
        $model = TaxiRide::query()->findOrFail($ride);

        $share = $invoices->revoke($request->user(), $model);

        return response()->json(['share' => $share, 'revoked' => true]);
    }

    public function email(Request $request, int $ride, TaxiInvoiceService $invoices): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:190'],
        ]);

        $model = TaxiRide::query()->findOrFail($ride);

        $invoices->email($request->user(), $model, $validated['email']);

        return response()->json([
            'sent' => true,
            'to' => $validated['email'],
        ]);
    }

    public function show(string $token, TaxiInvoiceService $invoices): JsonResponse
    {
        return response()->json([
            'invoice' => $invoices->publicInvoice($token),
            'server_time' => now()->toIso8601String(),
        ]);
    }

    public function pdf(Request $request, string $token, TaxiInvoiceService $invoices): Response
    {
        $ride = $invoices->publicRide($token);
        $invoice = $invoices->publicInvoiceFor($ride);
        $filename = Str::slug('taxi-'.$ride->code).'.pdf';
        $disposition = $request->boolean('download') ? 'attachment' : 'inline';

        return response($invoices->pdf($ride, $invoice), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition.'; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function page(string $token, TaxiInvoiceService $invoices): View
    {
        $invoice = $invoices->publicInvoice($token);

        return view('taxi.invoice', [
            'invoice' => $invoice,
            'token' => $token,
        ]);
    }
}
