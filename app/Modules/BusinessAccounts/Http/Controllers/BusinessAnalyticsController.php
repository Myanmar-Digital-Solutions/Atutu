<?php

namespace App\Modules\BusinessAccounts\Http\Controllers;

use App\Modules\BusinessAccounts\Services\BusinessAccountService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shared\Support\Csv;
use App\Modules\Shop\Models\Vendor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BusinessAnalyticsController extends Controller
{
    public function show(Request $request, BusinessAccountService $accounts): JsonResponse
    {
        $vendor = $this->vendor($request);
        $entitlements = $accounts->entitlements($vendor);

        if (! $entitlements['analytics']) {
            abort(403, 'Advanced analytics is not included in your plan.');
        }

        [$days, $from, $to] = $this->period($request);

        return response()->json([
            'data' => $accounts->analytics($vendor, $days, $from, $to),
        ]);
    }

    public function export(
        Request $request,
        BusinessAccountService $accounts,
        AuditLogger $audit,
    ): StreamedResponse {
        $vendor = $this->vendor($request);
        $entitlements = $accounts->entitlements($vendor);

        if (! $entitlements['analytics']) {
            abort(403, 'Advanced analytics is not included in your plan.');
        }

        [$days, $from, $to] = $this->period($request);
        $analytics = $accounts->analytics($vendor, $days, $from, $to);
        $currency = (string) ($analytics['currency'] ?? config('atutu.business_accounts.currency', 'MMK'));

        $audit->log('business.analytics_exported', $request->user(), $vendor, [
            'vendor_id' => $vendor->id,
            'days' => $analytics['period_days'],
            'from' => $analytics['from'],
            'to' => $analytics['to'],
        ]);

        return response()->streamDownload(function () use ($analytics, $currency): void {
            $handle = fopen('php://output', 'w');

            if ($handle === false) {
                return;
            }

            fputcsv($handle, Csv::row(['Date', 'Orders', 'Revenue ('.$currency.')', 'Items sold']));
            fputcsv($handle, Csv::row(['Total', $analytics['orders_count'], $analytics['gross_sales'], $analytics['items_sold']]));
            fputcsv($handle, Csv::row([]));

            foreach ($analytics['daily'] as $row) {
                fputcsv($handle, Csv::row([$row['date'], $row['orders'], $row['revenue'], '']));
            }

            fputcsv($handle, Csv::row([]));
            fputcsv($handle, Csv::row(['Top products']));
            fputcsv($handle, Csv::row(['Product', 'Quantity', 'Revenue ('.$currency.')']));

            foreach ($analytics['top_products'] as $product) {
                fputcsv($handle, Csv::row([$product['name'], $product['quantity'], $product['revenue']]));
            }

            fputcsv($handle, Csv::row([]));
            fputcsv($handle, Csv::row(['Top customers']));
            fputcsv($handle, Csv::row(['Customer', 'Orders', 'Revenue ('.$currency.')']));

            foreach ($analytics['top_customers'] as $customer) {
                fputcsv($handle, Csv::row([$customer['name'], $customer['orders'], $customer['revenue']]));
            }

            fclose($handle);
        }, 'atutu-business-analytics-'.$vendor->slug.'-'.now()->format('Ymd-His').'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @return array{0: int, 1: ?Carbon, 2: ?Carbon}
     */
    private function period(Request $request): array
    {
        $validated = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        return [
            (int) ($validated['days'] ?? config('atutu.business_accounts.analytics_default_days', 30)),
            isset($validated['from']) ? Carbon::parse($validated['from']) : null,
            isset($validated['to']) ? Carbon::parse($validated['to']) : null,
        ];
    }

    private function vendor(Request $request): Vendor
    {
        $vendor = $request->user()->vendor()->first();

        if ($vendor === null) {
            abort(403, 'Become a seller first.');
        }

        return $vendor;
    }
}
