<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Models\TradeInquiry;
use App\Modules\Trade\Models\TradeListing;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminTradeController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $state = (string) $request->query('state', 'all');
        $tradeType = (string) $request->query('type', 'all');
        $intent = (string) $request->query('intent', 'all');
        $category = (string) $request->query('category', 'all');

        if (! in_array($state, ['all', 'active', 'paused', 'closed', 'expired', 'featured'], true)) {
            $state = 'all';
        }

        if (! in_array($tradeType, TradeListing::TRADE_TYPES, true)) {
            $tradeType = 'all';
        }

        if (! in_array($intent, TradeListing::INTENTS, true)) {
            $intent = 'all';
        }

        if (! in_array($category, TradeListing::CATEGORIES, true)) {
            $category = 'all';
        }

        [$sort] = $this->resolveSort($request, [
            'newest' => 'id',
            'oldest' => 'id',
            'views' => 'views_count',
            'inquiries' => 'inquiries_count',
            'price' => 'price',
            'ending' => 'expires_at',
        ], 'newest');

        $trades = $this->filteredTrades($request, $search, $state, $tradeType, $intent, $category)
            ->when($sort === 'oldest', fn (Builder $q) => $q->orderBy('id'))
            ->when($sort === 'views', fn (Builder $q) => $q->orderByDesc('views_count'))
            ->when($sort === 'inquiries', fn (Builder $q) => $q->orderByDesc('inquiries_count'))
            ->when($sort === 'price', fn (Builder $q) => $q->orderByRaw('price IS NULL')->orderByDesc('price'))
            ->when($sort === 'ending', fn (Builder $q) => $q->orderByRaw('expires_at IS NULL')->orderBy('expires_at'))
            ->when($sort === 'newest', fn (Builder $q) => $q->orderByDesc('id'))
            ->paginate(100)
            ->withQueryString();

        $scope = fn (): Builder => TradeListing::query()
            ->when($intent !== 'all', fn (Builder $q) => $q->where('intent', $intent));

        $stats = [
            'total' => $scope()->count(),
            'active' => $scope()
                ->where('status', TradeListing::STATUS_ACTIVE)
                ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>=', now()))
                ->count(),
            'closed' => $scope()->where('status', TradeListing::STATUS_CLOSED)->count(),
            'expired' => $scope()->whereNotNull('expires_at')->where('expires_at', '<', now())->count(),
            'featured' => $scope()->where('is_featured', true)->count(),
            'inquiries' => TradeInquiry::query()
                ->when($intent !== 'all', fn (Builder $q) => $q->whereHas(
                    'listing',
                    fn (Builder $q) => $q->where('intent', $intent),
                ))
                ->count(),
            'sellers' => $scope()->distinct()->count('user_id'),
        ];

        $series = $this->dailySeries(
            $request,
            'trade_listings',
            'created_at',
            'COUNT(*)',
            14,
            $intent !== 'all' ? fn ($query) => $query->where('intent', $intent) : null,
        );

        return view('admin.trades.index', compact(
            'trades',
            'search',
            'state',
            'tradeType',
            'intent',
            'category',
            'sort',
            'stats',
            'series',
        ));
    }

    public function inquiries(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');

        if (! in_array($status, TradeInquiry::STATUSES, true)) {
            $status = 'all';
        }

        $inquiries = TradeInquiry::query()
            ->with(['listing', 'buyer'])
            ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('message', 'like', "%{$search}%")
                        ->orWhereHas('listing', fn (Builder $listing) => $listing
                            ->where('title', 'like', "%{$search}%"))
                        ->orWhereHas('buyer', fn (Builder $buyer) => $buyer->matchingSearch($search));
                });
            });

        $inquiries = $this->applyDateRange($inquiries, $request, 'created_at')
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $statusCounts = TradeInquiry::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $stats = ['total' => (int) $statusCounts->sum()];

        foreach (TradeInquiry::STATUSES as $option) {
            $stats[$option] = (int) ($statusCounts[$option] ?? 0);
        }

        return view('admin.trades.inquiries', compact('inquiries', 'search', 'status', 'stats'));
    }

    public function sellers(Request $request): View
    {
        $search = trim((string) $request->query('q'));

        $sellers = TradeListing::query()
            ->selectRaw(
                'user_id, COUNT(*) as listings_count,'
                .' SUM(CASE WHEN status = ? AND (expires_at IS NULL OR expires_at >= ?) THEN 1 ELSE 0 END) as active_count,'
                .' SUM(CASE WHEN is_featured = ? THEN 1 ELSE 0 END) as featured_count,'
                .' COALESCE(SUM(views_count), 0) as views_total,'
                .' MAX(created_at) as last_posted_at',
                [TradeListing::STATUS_ACTIVE, now()->toDateTimeString(), 1],
            )
            ->whereNotNull('user_id')
            ->when($search !== '', fn (Builder $query) => $query
                ->whereHas('seller', fn (Builder $seller) => $seller->matchingSearch($search)))
            ->with('seller')
            ->groupBy('user_id')
            ->orderByDesc('listings_count')
            ->orderByDesc('user_id')
            ->paginate(100)
            ->withQueryString();

        $inquiryTotals = TradeInquiry::query()
            ->join('trade_listings', 'trade_listings.id', '=', 'trade_inquiries.trade_listing_id')
            ->selectRaw('trade_listings.user_id, COUNT(*) as total')
            ->groupBy('trade_listings.user_id')
            ->pluck('total', 'user_id');

        $sellers->getCollection()->each(fn (TradeListing $seller) => $seller->setAttribute(
            'inquiries_total',
            (int) ($inquiryTotals[$seller->user_id] ?? 0),
        ));

        $stats = [
            'sellers' => TradeListing::query()->whereNotNull('user_id')->distinct()->count('user_id'),
            'listings' => TradeListing::query()->count(),
            'active' => TradeListing::query()
                ->where('status', TradeListing::STATUS_ACTIVE)
                ->where(fn (Builder $query) => $query
                    ->whereNull('expires_at')
                    ->orWhere('expires_at', '>=', now()))
                ->count(),
            'featured' => TradeListing::query()->where('is_featured', true)->count(),
            'inquiries' => TradeInquiry::query()->count(),
        ];

        return view('admin.trades.sellers', compact('sellers', 'search', 'stats'));
    }

    public function reports(Request $request): View
    {
        [$from, $to] = $this->dateRange($request);
        $from = $from ?? now()->subDays(29)->startOfDay();
        $to = $to ?? now()->endOfDay();

        $window = TradeListing::query()->whereBetween('created_at', [$from, $to]);
        $inquiryWindow = TradeInquiry::query()->whereBetween('created_at', [$from, $to]);

        $activeWindow = fn (): Builder => (clone $window)
            ->where('status', TradeListing::STATUS_ACTIVE)
            ->where(fn (Builder $query) => $query
                ->whereNull('expires_at')
                ->orWhere('expires_at', '>=', now()));

        $stats = [
            'listings' => (clone $window)->count(),
            'offers' => (clone $window)->where('intent', TradeListing::INTENT_OFFER)->count(),
            'wants' => (clone $window)->where('intent', TradeListing::INTENT_WANT)->count(),
            'active' => $activeWindow()->count(),
            'inquiries' => (clone $inquiryWindow)->count(),
            'sellers' => (clone $window)->distinct()->count('user_id'),
            'views' => (int) (clone $window)->sum('views_count'),
        ];

        $stats['average_price'] = (int) round((float) (clone $window)->whereNotNull('price')->avg('price'));
        $stats['inquiry_rate'] = $stats['listings'] > 0
            ? (int) round($stats['inquiries'] / $stats['listings'] * 100)
            : 0;

        $listingSeries = $this->dailySeries($request, 'trade_listings', 'created_at', 'COUNT(*)', 30);
        $inquirySeries = $this->dailySeries($request, 'trade_inquiries', 'created_at', 'COUNT(*)', 30);

        $categoryRows = (clone $window)
            ->selectRaw('category, COUNT(*) as total')
            ->groupBy('category')
            ->pluck('total', 'category');

        $categoryItems = collect(TradeListing::CATEGORIES)
            ->map(fn (string $category) => [
                'label' => ucfirst($category),
                'value' => (int) ($categoryRows[$category] ?? 0),
            ])
            ->filter(fn (array $item) => $item['value'] > 0)
            ->values();

        $typeLabels = [
            TradeListing::TYPE_B2B => 'B2B wholesale',
            TradeListing::TYPE_B2C => 'B2C retail',
            TradeListing::TYPE_MARKETPLACE => 'Marketplace',
        ];

        $typeRows = (clone $window)
            ->selectRaw('trade_type, COUNT(*) as total')
            ->groupBy('trade_type')
            ->pluck('total', 'trade_type');

        $typeItems = collect(TradeListing::TRADE_TYPES)
            ->map(fn (string $type) => [
                'label' => $typeLabels[$type] ?? ucfirst($type),
                'value' => (int) ($typeRows[$type] ?? 0),
            ])
            ->filter(fn (array $item) => $item['value'] > 0)
            ->values();

        $topSellerTotals = TradeInquiry::query()
            ->join('trade_listings', 'trade_listings.id', '=', 'trade_inquiries.trade_listing_id')
            ->whereBetween('trade_inquiries.created_at', [$from, $to])
            ->selectRaw('trade_listings.user_id, COUNT(*) as total')
            ->groupBy('trade_listings.user_id')
            ->orderByDesc('total')
            ->limit(8)
            ->pluck('total', 'user_id');

        $topSellerUsers = User::query()
            ->whereIn('id', $topSellerTotals->keys())
            ->get()
            ->keyBy('id');

        $sellerItems = $topSellerTotals->map(fn ($total, $userId) => [
            'label' => $topSellerUsers->get($userId)?->displayName() ?? 'Deleted member',
            'value' => (int) $total,
        ])->values();

        $locationItems = (clone $window)
            ->whereNotNull('location')
            ->where('location', '<>', '')
            ->selectRaw('location, COUNT(*) as total')
            ->groupBy('location')
            ->orderByDesc('total')
            ->limit(8)
            ->pluck('total', 'location')
            ->map(fn ($value, $label) => ['label' => $label, 'value' => (int) $value])
            ->values();

        $statusItems = collect([
            ['label' => 'Active', 'value' => $activeWindow()->count(), 'tone' => 'is-green'],
            ['label' => 'Paused', 'value' => (clone $window)->where('status', TradeListing::STATUS_PAUSED)->count(), 'tone' => 'is-amber'],
            ['label' => 'Closed', 'value' => (clone $window)->where('status', TradeListing::STATUS_CLOSED)->count(), 'tone' => 'is-gray'],
            ['label' => 'Expired', 'value' => (clone $window)->whereNotNull('expires_at')->where('expires_at', '<', now())->count(), 'tone' => 'is-red'],
        ])->filter(fn (array $item) => $item['value'] > 0)->values();

        return view('admin.trades.reports', compact(
            'from',
            'to',
            'stats',
            'listingSeries',
            'inquirySeries',
            'categoryItems',
            'typeItems',
            'sellerItems',
            'locationItems',
            'statusItems',
        ));
    }

    public function exportList(Request $request, AuditLogger $audit): StreamedResponse
    {
        $search = trim((string) $request->query('q'));
        $state = (string) $request->query('state', 'all');
        $tradeType = (string) $request->query('type', 'all');
        $intent = (string) $request->query('intent', 'all');
        $category = (string) $request->query('category', 'all');

        $rows = $this->filteredTrades(
            $request,
            $search,
            in_array($state, ['all', 'active', 'paused', 'closed', 'expired', 'featured'], true) ? $state : 'all',
            in_array($tradeType, TradeListing::TRADE_TYPES, true) ? $tradeType : 'all',
            in_array($intent, TradeListing::INTENTS, true) ? $intent : 'all',
            in_array($category, TradeListing::CATEGORIES, true) ? $category : 'all',
        )
            ->orderByDesc('id')
            ->cursor()
            ->map(fn (TradeListing $trade) => [
                $trade->id,
                $trade->title,
                $trade->slug,
                $trade->trade_type,
                $trade->intent,
                $trade->category,
                $trade->seller?->displayName(),
                $trade->price,
                $trade->currency,
                $trade->quantity,
                $trade->unit,
                $trade->min_order,
                $trade->location,
                $trade->status,
                $trade->is_featured ? 'featured' : '',
                (int) $trade->views_count,
                (int) $trade->inquiries_count,
                optional($trade->expires_at)->toDateTimeString(),
                optional($trade->created_at)->toDateTimeString(),
            ]);

        $audit->log('admin.trade_listings_exported', $request->user(), null, [
            'search' => $search,
            'state' => $state,
            'type' => $tradeType,
            'intent' => $intent,
            'category' => $category,
        ]);

        return $this->csvDownload(
            'atutu-trades-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Title', 'Slug', 'Trade type', 'Intent', 'Category', 'Seller', 'Price', 'Currency', 'Quantity', 'Unit', 'Min order', 'Location', 'Status', 'Featured', 'Views', 'Inquiries', 'Expires', 'Created'],
            $rows,
        );
    }

    public function show(TradeListing $trade): View
    {
        $trade->load([
            'seller',
            'inquiries' => fn ($query) => $query->with('buyer')->latest('id'),
        ])->loadCount('inquiries');

        return view('admin.trades.show', compact('trade'));
    }

    public function updateStatus(Request $request, TradeListing $trade, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(TradeListing::STATUSES)],
        ]);

        $trade->forceFill(['status' => $validated['status']])->save();

        $audit->log('admin.trade_listing_updated', $request->user(), $trade, [
            'status' => $trade->status,
        ]);

        return back()->with('status', 'Trade listing #'.$trade->id.' is now '.$trade->status.'.');
    }

    public function toggleFeatured(Request $request, TradeListing $trade, AuditLogger $audit): RedirectResponse
    {
        $trade->forceFill(['is_featured' => ! $trade->is_featured])->save();

        $audit->log('admin.trade_listing_updated', $request->user(), $trade, [
            'is_featured' => $trade->is_featured,
        ]);

        return back()->with('status', 'Trade listing #'.$trade->id.' '.($trade->is_featured ? 'featured' : 'unfeatured').'.');
    }

    public function destroy(Request $request, TradeListing $trade, AuditLogger $audit): RedirectResponse
    {
        $id = $trade->id;
        $trade->delete();

        $audit->log('admin.trade_listing_deleted', $request->user(), null, ['trade_listing_id' => $id]);

        return redirect()
            ->route('admin.trades.index', ['intent' => $trade->intent])
            ->with('status', 'Trade listing #'.$id.' deleted.');
    }

    private function filteredTrades(
        Request $request,
        string $search,
        string $state,
        string $tradeType,
        string $intent,
        string $category,
    ): Builder {
        $query = TradeListing::query()
            ->with('seller')
            ->withCount('inquiries')
            ->when($state === 'active', fn (Builder $query) => $query
                ->where('status', TradeListing::STATUS_ACTIVE)
                ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>=', now())))
            ->when($state === 'paused', fn (Builder $query) => $query->where('status', TradeListing::STATUS_PAUSED))
            ->when($state === 'closed', fn (Builder $query) => $query->where('status', TradeListing::STATUS_CLOSED))
            ->when($state === 'expired', fn (Builder $query) => $query
                ->whereNotNull('expires_at')
                ->where('expires_at', '<', now()))
            ->when($state === 'featured', fn (Builder $query) => $query->where('is_featured', true))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('title', 'like', "%{$search}%")
                        ->orWhere('slug', 'like', "%{$search}%")
                        ->orWhere('location', 'like', "%{$search}%")
                        ->orWhere('id', 'like', "%{$search}%")
                        ->orWhereHas('seller', function (Builder $query) use ($search): void {
                            $query->matchingSearch($search);
                        });
                });
            })
            ->when($tradeType !== 'all', fn (Builder $query) => $query->where('trade_type', $tradeType))
            ->when($intent !== 'all', fn (Builder $query) => $query->where('intent', $intent))
            ->when($category !== 'all', fn (Builder $query) => $query->where('category', $category));

        return $this->applyDateRange($query, $request, 'created_at');
    }
}
