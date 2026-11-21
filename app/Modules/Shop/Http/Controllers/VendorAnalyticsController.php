<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\OrderItem;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ShopReturnRequest;
use App\Modules\Shop\Models\Vendor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class VendorAnalyticsController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $vendor = $this->vendor($request);

        $validated = $request->validate([
            'days' => ['nullable', 'integer', Rule::in([7, 30, 90])],
        ]);

        $days = (int) ($validated['days'] ?? 30);
        $start = now()->subDays($days - 1)->startOfDay();
        $previousStart = $start->copy()->subDays($days);

        $current = $this->totals($vendor, $start, null);
        $previous = $this->totals($vendor, $previousStart, $start->copy()->subSecond());

        $growth = $previous['revenue'] > 0
            ? (int) round((($current['revenue'] - $previous['revenue']) / $previous['revenue']) * 100)
            : null;

        $daily = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('order_items.vendor_id', $vendor->id)
            ->where('orders.payment_status', Order::PAYMENT_PAID)
            ->whereNotIn('orders.status', [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED])
            ->where('orders.created_at', '>=', $start)
            ->selectRaw('DATE(orders.created_at) AS day')
            ->selectRaw('COALESCE(SUM(order_items.vendor_amount), 0) AS revenue')
            ->selectRaw('COALESCE(SUM(order_items.quantity), 0) AS items')
            ->selectRaw('COUNT(DISTINCT orders.id) AS orders')
            ->groupBy('day')
            ->orderBy('day')
            ->get()
            ->map(fn ($row) => [
                'date' => (string) $row->day,
                'revenue' => (int) $row->revenue,
                'items' => (int) $row->items,
                'orders' => (int) $row->orders,
            ])
            ->values()
            ->all();

        $topProducts = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('order_items.vendor_id', $vendor->id)
            ->where('orders.payment_status', Order::PAYMENT_PAID)
            ->whereNotIn('orders.status', [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED])
            ->where('orders.created_at', '>=', $start)
            ->selectRaw('order_items.product_id, order_items.name')
            ->selectRaw('COALESCE(SUM(order_items.quantity), 0) AS units')
            ->selectRaw('COALESCE(SUM(order_items.line_total), 0) AS gross')
            ->selectRaw('COALESCE(SUM(order_items.vendor_amount), 0) AS revenue')
            ->groupBy('order_items.product_id', 'order_items.name')
            ->orderByDesc('units')
            ->limit(5)
            ->get()
            ->map(fn ($row) => [
                'product_id' => (int) $row->product_id,
                'name' => (string) $row->name,
                'units' => (int) $row->units,
                'gross' => (int) $row->gross,
                'revenue' => (int) $row->revenue,
            ])
            ->values()
            ->all();

        $returns = ShopReturnRequest::query()
            ->where('vendor_id', $vendor->id)
            ->where('created_at', '>=', $start);

        $pendingPayout = (int) OrderItem::query()
            ->where('vendor_id', $vendor->id)
            ->where('payout_status', OrderItem::PAYOUT_PENDING)
            ->sum('vendor_amount');

        $threshold = max(0, (int) config('atutu.shop.low_stock_threshold', 5));

        return response()->json([
            'data' => [
                'range_days' => $days,
                'from' => $start->toIso8601String(),
                'currency' => (string) config('atutu.shop.currency', 'MMK'),
                'summary' => $current + [
                    'growth_percent' => $growth,
                    'pending_payout' => $pendingPayout,
                    'wallet_balance' => (int) ($vendor->user?->wallet?->balance ?? 0),
                    'returns_count' => (clone $returns)->count(),
                    'returns_refunded' => (int) (clone $returns)
                        ->where('refund_status', ShopReturnRequest::REFUND_REFUNDED)
                        ->sum('refund_amount'),
                    'low_stock_products' => Product::query()
                        ->where('vendor_id', $vendor->id)
                        ->where('is_active', true)
                        ->where('stock_quantity', '>', 0)
                        ->where('stock_quantity', '<=', $threshold)
                        ->count(),
                    'products_count' => Product::query()
                        ->where('vendor_id', $vendor->id)
                        ->where('is_active', true)
                        ->count(),
                ],
                'daily' => $daily,
                'top_products' => $topProducts,
            ],
        ]);
    }

    /**
     * @return array{gross: int, revenue: int, commission: int, orders: int, items_sold: int}
     */
    private function totals(Vendor $vendor, \DateTimeInterface $from, ?\DateTimeInterface $to): array
    {
        $query = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('order_items.vendor_id', $vendor->id)
            ->where('orders.payment_status', Order::PAYMENT_PAID)
            ->whereNotIn('orders.status', [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED])
            ->where('orders.created_at', '>=', $from)
            ->when($to !== null, fn ($query) => $query->where('orders.created_at', '<=', $to));

        $row = $query
            ->selectRaw('COALESCE(SUM(order_items.line_total), 0) AS gross')
            ->selectRaw('COALESCE(SUM(order_items.vendor_amount), 0) AS revenue')
            ->selectRaw('COALESCE(SUM(order_items.commission_amount), 0) AS commission')
            ->selectRaw('COALESCE(SUM(order_items.quantity), 0) AS items_sold')
            ->selectRaw('COUNT(DISTINCT orders.id) AS orders')
            ->first();

        return [
            'gross' => (int) ($row->gross ?? 0),
            'revenue' => (int) ($row->revenue ?? 0),
            'commission' => (int) ($row->commission ?? 0),
            'orders' => (int) ($row->orders ?? 0),
            'items_sold' => (int) ($row->items_sold ?? 0),
        ];
    }

    private function vendor(Request $request): Vendor
    {
        $vendor = $request->user()->vendor()->first();

        if ($vendor === null) {
            abort(403, 'Become a seller first.');
        }

        if ($vendor->isPending()) {
            abort(403, 'Your seller application is still under review.');
        }

        if ($vendor->isRejected()) {
            abort(403, 'Your seller application was rejected. Update it and resubmit.');
        }

        if (! $vendor->isActive()) {
            abort(403, 'Your shop is suspended. Contact support.');
        }

        return $vendor;
    }
}
