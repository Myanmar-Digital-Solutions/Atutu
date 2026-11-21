<?php

namespace App\Modules\Trade\Services;

use App\Modules\Trade\Models\TradeNegotiation;
use App\Modules\Trade\Models\TradeOrder;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeQuote;
use App\Modules\Trade\Models\TradeRfq;
use App\Modules\Trade\Models\TradeRfqInvite;
use App\Modules\Trade\Support\TradeMoney;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Windowed trade analytics. Every figure is a cohort count of rows created
 * inside the window, so later status changes never rewrite history; value
 * columns are grouped by their own currency instead of being converted.
 */
class TradeAnalyticsService
{
    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    public function resolveWindow(?string $from = null, ?string $to = null): array
    {
        $defaultDays = max(1, (int) config('atutu.trades.analytics.default_window_days', 30));
        $maxDays = max($defaultDays, (int) config('atutu.trades.analytics.max_window_days', 365));

        $toDate = $to !== null && trim($to) !== ''
            ? Carbon::parse($to)
            : now();
        $fromDate = $from !== null && trim($from) !== ''
            ? Carbon::parse($from)
            : $toDate->copy()->subDays($defaultDays - 1);

        $fromDate = $fromDate->startOfDay();
        $toDate = $toDate->endOfDay();

        if ($fromDate->greaterThan($toDate)) {
            throw ValidationException::withMessages([
                'from' => ['The start date must be before the end date.'],
            ]);
        }

        $days = (int) floor($fromDate->diffInDays($toDate)) + 1;

        if ($days > $maxDays) {
            throw ValidationException::withMessages([
                'from' => ['Choose a window of at most '.$maxDays.' days.'],
            ]);
        }

        return [$fromDate, $toDate];
    }

    /**
     * @return array<string, mixed>
     */
    public function organization(TradeOrganization $organization, Carbon $from, Carbon $to): array
    {
        $id = (int) $organization->id;

        $rfqQuery = TradeRfq::query()
            ->where('buyer_org_id', $id)
            ->whereBetween('created_at', [$from, $to]);
        $rfqIds = (clone $rfqQuery)->pluck('id');

        $quotesReceived = TradeQuote::query()
            ->whereIn('rfq_id', $rfqIds)
            ->whereBetween('created_at', [$from, $to]);

        $rfqs = (clone $rfqQuery)->count();
        $quotesReceivedCount = (clone $quotesReceived)->count();
        $quotesAcceptedBuyer = (clone $quotesReceived)->where('status', TradeQuote::STATUS_ACCEPTED);

        $quoteQuery = TradeQuote::query()
            ->where('supplier_org_id', $id)
            ->whereBetween('created_at', [$from, $to]);
        $quotesSent = (clone $quoteQuery)->where('status', '!=', TradeQuote::STATUS_DRAFT)->count();
        $quotesAccepted = (clone $quoteQuery)->where('status', TradeQuote::STATUS_ACCEPTED)->count();
        $invites = TradeRfqInvite::query()
            ->where('supplier_org_id', $id)
            ->whereBetween('created_at', [$from, $to])
            ->count();

        $orderQuery = TradeOrder::query()
            ->where(fn (Builder $query) => $query
                ->where('buyer_org_id', $id)
                ->orWhere('seller_org_id', $id))
            ->whereBetween('created_at', [$from, $to]);

        $orders = (clone $orderQuery)->count();
        $completed = (clone $orderQuery)->where('status', TradeOrder::STATUS_COMPLETED)->count();
        $cancelled = (clone $orderQuery)
            ->whereIn('status', [TradeOrder::STATUS_CANCELLED, TradeOrder::STATUS_REFUNDED])
            ->count();
        $disputed = (clone $orderQuery)->where('status', TradeOrder::STATUS_DISPUTED)->count();

        $gmv = $this->sumByCurrency(clone $orderQuery, 'total');
        $commission = $this->sumByCurrency(clone $orderQuery, 'commission_amount');

        return [
            'organization' => [
                'id' => $id,
                'name' => $organization->name,
                'slug' => $organization->slug,
            ],
            'window' => $this->windowPayload($from, $to),
            'currency' => TradeMoney::currency(),
            'buyer' => [
                'rfqs' => $rfqs,
                'quotes_received' => $quotesReceivedCount,
                'negotiations' => TradeNegotiation::query()
                    ->where('buyer_org_id', $id)
                    ->whereBetween('created_at', [$from, $to])
                    ->count(),
                'awards' => (clone $rfqQuery)->where('status', TradeRfq::STATUS_AWARDED)->count(),
                'awarded_value' => $this->sumByCurrency($quotesAcceptedBuyer, 'total_amount'),
                'rfq_quote_rate' => $this->percentage(
                    (clone $quotesReceived)->distinct()->count('rfq_id'),
                    $rfqs,
                ),
                'rfq_award_rate' => $this->percentage(
                    (clone $rfqQuery)->where('status', TradeRfq::STATUS_AWARDED)->count(),
                    $rfqs,
                ),
            ],
            'seller' => [
                'invites' => $invites,
                'quotes_sent' => $quotesSent,
                'quotes_accepted' => $quotesAccepted,
                'negotiations' => TradeNegotiation::query()
                    ->where('supplier_org_id', $id)
                    ->whereBetween('created_at', [$from, $to])
                    ->count(),
                'orders_won' => (clone $orderQuery)->where('seller_org_id', $id)->count(),
                'won_value' => $this->sumByCurrency(
                    (clone $orderQuery)->where('seller_org_id', $id),
                    'total',
                ),
                'invite_response_rate' => $this->percentage($quotesSent, $invites),
                'quote_win_rate' => $this->percentage($quotesAccepted, $quotesSent),
            ],
            'orders' => [
                'total' => $orders,
                'completed' => $completed,
                'cancelled' => $cancelled,
                'disputed' => $disputed,
                'gmv' => $gmv,
                'commission' => $commission,
                'average_value' => $this->averageByCurrency($gmv, $orders),
                'completion_rate' => $this->percentage($completed, $orders),
            ],
            'series' => $this->dailySeries(
                $from,
                $to,
                TradeRfq::query()->where('buyer_org_id', $id),
                TradeQuote::query()->where('supplier_org_id', $id),
                TradeOrder::query()->where(fn (Builder $query) => $query
                    ->where('buyer_org_id', $id)
                    ->orWhere('seller_org_id', $id)),
            ),
            'top' => [
                'counterparties' => $this->counterparties($id, $from, $to),
                'categories' => $this->topCategories($from, $to, $id, $id),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function platform(Carbon $from, Carbon $to): array
    {
        $rfqQuery = TradeRfq::query()->whereBetween('created_at', [$from, $to]);
        $quoteQuery = TradeQuote::query()->whereBetween('created_at', [$from, $to]);
        $orderQuery = TradeOrder::query()->whereBetween('created_at', [$from, $to]);

        $rfqs = (clone $rfqQuery)->count();
        $quotedRfqs = (clone $quoteQuery)->distinct()->count('rfq_id');
        $quotes = (clone $quoteQuery)->count();
        $quotesAccepted = (clone $quoteQuery)->where('status', TradeQuote::STATUS_ACCEPTED)->count();
        $orders = (clone $orderQuery)->count();
        $completed = (clone $orderQuery)->where('status', TradeOrder::STATUS_COMPLETED)->count();
        $ordersFromQuotes = (clone $orderQuery)->whereNotNull('quote_id')->count();

        $gmv = $this->sumByCurrency(clone $orderQuery, 'total');

        return [
            'window' => $this->windowPayload($from, $to),
            'currency' => TradeMoney::currency(),
            'totals' => [
                'rfqs' => $rfqs,
                'quotes' => $quotes,
                'quotes_accepted' => $quotesAccepted,
                'orders' => $orders,
                'completed_orders' => $completed,
                'organizations' => TradeOrganization::query()
                    ->where('status', TradeOrganization::STATUS_ACTIVE)
                    ->count(),
                'buyers' => (clone $orderQuery)->whereNotNull('buyer_org_id')->distinct()->count('buyer_org_id'),
                'sellers' => (clone $orderQuery)->whereNotNull('seller_org_id')->distinct()->count('seller_org_id'),
                'gmv' => $gmv,
                'commission' => $this->sumByCurrency(clone $orderQuery, 'commission_amount'),
            ],
            'conversion' => [
                'rfq_to_quote' => $this->percentage($quotedRfqs, $rfqs),
                'quote_to_order' => $this->percentage($ordersFromQuotes, $quotes),
                'order_completion' => $this->percentage($completed, $orders),
            ],
            'modes' => $this->modeBreakdown($orderQuery),
            'top_sellers' => $this->topSellers($from, $to),
            'top_categories' => $this->topCategories($from, $to),
            'series' => $this->dailySeries(
                $from,
                $to,
                TradeRfq::query(),
                TradeQuote::query(),
                TradeOrder::query(),
            ),
        ];
    }

    /**
     * @return array{from: string, to: string, days: int}
     */
    private function windowPayload(Carbon $from, Carbon $to): array
    {
        return [
            'from' => $from->toIso8601String(),
            'to' => $to->toIso8601String(),
            'days' => (int) floor($from->diffInDays($to)) + 1,
        ];
    }

    /**
     * @return list<array{date: string, rfqs: int, quotes: int, orders: int}>
     */
    private function dailySeries(Carbon $from, Carbon $to, Builder $rfqs, Builder $quotes, Builder $orders): array
    {
        $rfqDays = $this->dailyCounts($rfqs, $from, $to);
        $quoteDays = $this->dailyCounts($quotes, $from, $to);
        $orderDays = $this->dailyCounts($orders, $from, $to);

        $series = [];
        $cursor = $from->copy()->startOfDay();
        $end = $to->copy()->startOfDay();

        while ($cursor->lessThanOrEqualTo($end)) {
            $day = $cursor->toDateString();
            $series[] = [
                'date' => $day,
                'rfqs' => (int) ($rfqDays[$day] ?? 0),
                'quotes' => (int) ($quoteDays[$day] ?? 0),
                'orders' => (int) ($orderDays[$day] ?? 0),
            ];
            $cursor->addDay();
        }

        return $series;
    }

    /**
     * @return array<string, int>
     */
    private function dailyCounts(Builder $query, Carbon $from, Carbon $to): array
    {
        return $query
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('DATE(created_at) as day, COUNT(*) as total')
            ->groupBy('day')
            ->pluck('total', 'day')
            ->mapWithKeys(fn ($total, $day) => [(string) $day => (int) $total])
            ->all();
    }

    /**
     * @return list<array{id: int, name: string, orders: int, value: array<string, int>}>
     */
    private function counterparties(int $organizationId, Carbon $from, Carbon $to): array
    {
        $rows = TradeOrder::query()
            ->whereBetween('created_at', [$from, $to])
            ->where(fn (Builder $query) => $query
                ->where('buyer_org_id', $organizationId)
                ->orWhere('seller_org_id', $organizationId))
            ->selectRaw('buyer_org_id, seller_org_id, currency, COUNT(*) as orders, SUM(total) as value')
            ->groupBy('buyer_org_id', 'seller_org_id', 'currency')
            ->get();

        $aggregate = [];

        foreach ($rows as $row) {
            $other = (int) $row->buyer_org_id === $organizationId
                ? (int) $row->seller_org_id
                : (int) $row->buyer_org_id;

            if ($other <= 0 || $other === $organizationId) {
                continue;
            }

            $aggregate[$other]['orders'] = ($aggregate[$other]['orders'] ?? 0) + (int) $row->orders;
            $currency = (string) ($row->currency ?: TradeMoney::currency());
            $aggregate[$other]['value'][$currency] = ($aggregate[$other]['value'][$currency] ?? 0) + (int) $row->value;
        }

        $limit = max(1, (int) config('atutu.trades.analytics.top_limit', 5));

        uasort($aggregate, fn (array $a, array $b) => $b['orders'] <=> $a['orders']);
        $aggregate = array_slice($aggregate, 0, $limit, true);

        $names = TradeOrganization::query()
            ->whereIn('id', array_keys($aggregate))
            ->pluck('name', 'id');

        $result = [];

        foreach ($aggregate as $id => $data) {
            ksort($data['value']);
            $result[] = [
                'id' => (int) $id,
                'name' => (string) ($names[$id] ?? 'Organization #'.$id),
                'orders' => (int) $data['orders'],
                'value' => $data['value'],
            ];
        }

        return $result;
    }

    /**
     * @return list<array{id: int, name: string, orders: int, value: array<string, int>}>
     */
    private function topSellers(Carbon $from, Carbon $to): array
    {
        $limit = max(1, (int) config('atutu.trades.analytics.top_limit', 5));

        $rows = TradeOrder::query()
            ->whereBetween('created_at', [$from, $to])
            ->whereNotNull('seller_org_id')
            ->selectRaw('seller_org_id, currency, COUNT(*) as orders, SUM(total) as value')
            ->groupBy('seller_org_id', 'currency')
            ->get();

        $aggregate = [];

        foreach ($rows as $row) {
            $id = (int) $row->seller_org_id;
            $aggregate[$id]['orders'] = ($aggregate[$id]['orders'] ?? 0) + (int) $row->orders;
            $currency = (string) ($row->currency ?: TradeMoney::currency());
            $aggregate[$id]['value'][$currency] = ($aggregate[$id]['value'][$currency] ?? 0) + (int) $row->value;
        }

        uasort($aggregate, fn (array $a, array $b) => $b['orders'] <=> $a['orders']);
        $aggregate = array_slice($aggregate, 0, $limit, true);

        $names = TradeOrganization::query()
            ->whereIn('id', array_keys($aggregate))
            ->pluck('name', 'id');

        $result = [];

        foreach ($aggregate as $id => $data) {
            ksort($data['value']);
            $result[] = [
                'id' => (int) $id,
                'name' => (string) ($names[$id] ?? 'Organization #'.$id),
                'orders' => (int) $data['orders'],
                'value' => $data['value'],
            ];
        }

        return $result;
    }

    /**
     * @return list<array{mode: string, orders: int, value: array<string, int>}>
     */
    private function modeBreakdown(Builder $orderQuery): array
    {
        $rows = (clone $orderQuery)
            ->selectRaw('mode, currency, COUNT(*) as orders, SUM(total) as value')
            ->groupBy('mode', 'currency')
            ->get();

        $aggregate = [];

        foreach ($rows as $row) {
            $mode = (string) $row->mode;
            $aggregate[$mode]['orders'] = ($aggregate[$mode]['orders'] ?? 0) + (int) $row->orders;
            $currency = (string) ($row->currency ?: TradeMoney::currency());
            $aggregate[$mode]['value'][$currency] = ($aggregate[$mode]['value'][$currency] ?? 0) + (int) $row->value;
        }

        $result = [];

        foreach ($aggregate as $mode => $data) {
            ksort($data['value']);
            $result[] = ['mode' => $mode, 'orders' => (int) $data['orders'], 'value' => $data['value']];
        }

        usort($result, fn (array $a, array $b) => $b['orders'] <=> $a['orders']);

        return $result;
    }

    /**
     * @return list<array{category: string, rfqs: int, quotes: int}>
     */
    private function topCategories(Carbon $from, Carbon $to, ?int $buyerOrgId = null, ?int $supplierOrgId = null): array
    {
        $rfqs = TradeRfq::query()
            ->whereBetween('created_at', [$from, $to])
            ->when($buyerOrgId !== null, fn (Builder $query) => $query->where('buyer_org_id', $buyerOrgId))
            ->selectRaw('category, COUNT(*) as total')
            ->groupBy('category')
            ->pluck('total', 'category');

        $quotes = TradeQuote::query()
            ->join('trade_rfqs', 'trade_rfqs.id', '=', 'trade_quotes.rfq_id')
            ->whereBetween('trade_quotes.created_at', [$from, $to])
            ->when($supplierOrgId !== null, fn (Builder $query) => $query->where('trade_quotes.supplier_org_id', $supplierOrgId))
            ->selectRaw('trade_rfqs.category as category, COUNT(*) as total')
            ->groupBy('trade_rfqs.category')
            ->pluck('total', 'trade_rfqs.category');

        $categories = [];

        foreach ($rfqs as $category => $total) {
            $categories[(string) $category]['rfqs'] = (int) $total;
        }

        foreach ($quotes as $category => $total) {
            $categories[(string) $category]['quotes'] = (int) $total;
        }

        uasort($categories, fn (array $a, array $b) => (($b['rfqs'] ?? 0) + ($b['quotes'] ?? 0)) <=> (($a['rfqs'] ?? 0) + ($a['quotes'] ?? 0)));

        $limit = max(1, (int) config('atutu.trades.analytics.top_limit', 5));
        $result = [];

        foreach (array_slice($categories, 0, $limit, true) as $category => $data) {
            $result[] = [
                'category' => (string) $category,
                'rfqs' => (int) ($data['rfqs'] ?? 0),
                'quotes' => (int) ($data['quotes'] ?? 0),
            ];
        }

        return $result;
    }

    /**
     * @return array<string, int>
     */
    private function sumByCurrency(Builder $query, string $column): array
    {
        return $query
            ->selectRaw('currency, SUM('.$column.') as total')
            ->groupBy('currency')
            ->get()
            ->mapWithKeys(fn ($row) => [(string) $row->currency => (int) $row->total])
            ->sortKeys()
            ->all();
    }

    /**
     * @param  array<string, int>  $totals
     * @return array<string, int>
     */
    private function averageByCurrency(array $totals, int $count): array
    {
        if ($count < 1) {
            return [];
        }

        return array_map(fn (int $total) => (int) round($total / $count), $totals);
    }

    private function percentage(int $numerator, int $denominator): float
    {
        return $denominator < 1 ? 0.0 : round($numerator / $denominator * 100, 1);
    }
}
