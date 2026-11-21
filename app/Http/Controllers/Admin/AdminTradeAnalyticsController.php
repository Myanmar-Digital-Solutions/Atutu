<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Models\TradeOrder;
use App\Modules\Trade\Services\TradeAnalyticsService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminTradeAnalyticsController extends Controller
{
    use InteractsWithAdminPanel;

    public function __construct(private readonly TradeAnalyticsService $analytics) {}

    public function index(Request $request): View
    {
        [$from, $to] = $this->analytics->resolveWindow($request->query('from'), $request->query('to'));
        $data = $this->analytics->platform($from, $to);

        $orderSeries = $this->chartSeries($data['series'], 'orders');
        $quoteSeries = $this->chartSeries($data['series'], 'quotes');

        $sellerItems = collect($data['top_sellers'])->map(fn (array $seller) => [
            'label' => $seller['name'],
            'value' => $seller['orders'],
        ]);

        $categoryItems = collect($data['top_categories'])->map(fn (array $category) => [
            'label' => ucfirst($category['category']),
            'value' => $category['rfqs'] + $category['quotes'],
        ]);

        $modeItems = collect($data['modes'])->map(fn (array $mode) => [
            'label' => strtoupper($mode['mode']),
            'value' => $mode['orders'],
        ]);

        return view('admin.trades.analytics', compact(
            'data',
            'from',
            'to',
            'orderSeries',
            'quoteSeries',
            'sellerItems',
            'categoryItems',
            'modeItems',
        ));
    }

    public function export(Request $request, AuditLogger $audit): StreamedResponse
    {
        [$from, $to] = $this->analytics->resolveWindow($request->query('from'), $request->query('to'));

        $rows = TradeOrder::query()
            ->with(['buyerOrg', 'sellerOrg'])
            ->whereBetween('created_at', [$from, $to])
            ->orderBy('id')
            ->cursor()
            ->map(fn (TradeOrder $order) => [
                $order->number,
                optional($order->created_at)->toDateTimeString(),
                $order->mode,
                $order->status,
                $order->buyerOrg?->name,
                $order->sellerOrg?->name,
                $order->currency,
                (int) $order->total,
                (int) $order->commission_amount,
                $order->payment_status,
                $order->escrow_status,
            ]);

        $audit->log('admin.trade_analytics_exported', $request->user(), null, [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
        ]);

        return $this->csvDownload(
            'atutu-trade-orders-'.$from->format('Ymd').'-'.$to->format('Ymd').'.csv',
            ['Order', 'Created', 'Mode', 'Status', 'Buyer', 'Seller', 'Currency', 'Total', 'Commission', 'Payment', 'Escrow'],
            $rows,
        );
    }

    /**
     * @param  list<array{date: string, rfqs: int, quotes: int, orders: int}>  $series
     * @return list<array{label: string, value: int}>
     */
    private function chartSeries(array $series, string $field): array
    {
        if (count($series) > 62) {
            $series = array_map(
                fn (array $chunk) => [
                    'date' => $chunk[0]['date'],
                    $field => array_sum(array_column($chunk, $field)),
                ],
                array_chunk($series, 7),
            );
        }

        return array_map(fn (array $point) => [
            'label' => Carbon::parse($point['date'])->format('M j'),
            'value' => (int) $point[$field],
        ], $series);
    }
}
