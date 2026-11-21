@php
    $tradeCounts = \App\Modules\Trade\Models\TradeListing::query()
        ->selectRaw('intent, COUNT(*) as total')
        ->groupBy('intent')
        ->pluck('total', 'intent');
    $tradeFeaturedCount = \App\Modules\Trade\Models\TradeListing::query()
        ->where('is_featured', true)
        ->count();
    $tradePendingInquiries = \App\Modules\Trade\Models\TradeInquiry::query()
        ->where('status', \App\Modules\Trade\Models\TradeInquiry::STATUS_PENDING)
        ->count();
    $tradePendingVerifications = \App\Modules\Trade\Models\TradeVerification::query()
        ->pending()
        ->count();
    $tradeProducts = \App\Modules\Trade\Models\TradeProduct::query()->count();
    $tradeOpenEscrow = \App\Modules\Trade\Models\TradeEscrowHold::query()
        ->whereIn('status', [
            \App\Modules\Trade\Models\TradeEscrowHold::STATUS_FUNDED,
            \App\Modules\Trade\Models\TradeEscrowHold::STATUS_PARTIALLY_RELEASED,
            \App\Modules\Trade\Models\TradeEscrowHold::STATUS_FROZEN,
        ])
        ->count();
    $tradeOpenDisputes = \App\Modules\Trade\Models\TradeDispute::query()
        ->whereIn('status', \App\Modules\Trade\Models\TradeDispute::OPEN_STATUSES)
        ->count();
    $tradeLiveTenders = \App\Modules\Trade\Models\TradeTender::query()
        ->whereIn('status', [
            \App\Modules\Trade\Models\TradeTender::STATUS_PUBLISHED,
            \App\Modules\Trade\Models\TradeTender::STATUS_CLOSED,
            \App\Modules\Trade\Models\TradeTender::STATUS_EVALUATING,
        ])
        ->count();
    $tradeOpenRiskFlags = \App\Modules\Trade\Models\TradeRiskFlag::query()
        ->where('status', \App\Modules\Trade\Models\TradeRiskFlag::STATUS_OPEN)
        ->count();
    $tradePendingScreening = \App\Modules\Trade\Models\TradeScreeningResult::query()
        ->whereIn('status', [
            \App\Modules\Trade\Models\TradeScreeningResult::STATUS_POTENTIAL,
            \App\Modules\Trade\Models\TradeScreeningResult::STATUS_CONFIRMED,
        ])
        ->count();
    $tradeOpenSignatures = \App\Modules\Trade\Models\TradeSignatureRequest::query()
        ->open()
        ->count();

    $tradeIntent = (string) request()->query('intent', 'all');
    $tradeState = (string) request()->query('state', 'all');
    $onListings = request()->routeIs('admin.trades.index', 'admin.trades.show');
    $shownIntent = ($trade->intent ?? null) ?? $tradeIntent;
    $intentTabActive = $onListings && $tradeState !== 'featured';

    $tradeTabs = [
        ['route' => 'admin.trades.index', 'params' => [], 'label' => 'Overview', 'active' => $onListings && $tradeIntent === 'all' && $tradeState !== 'featured', 'count' => null],
        ['route' => 'admin.trades.index', 'params' => ['intent' => \App\Modules\Trade\Models\TradeListing::INTENT_OFFER], 'label' => 'Offers', 'active' => $intentTabActive && $shownIntent === \App\Modules\Trade\Models\TradeListing::INTENT_OFFER, 'count' => (int) ($tradeCounts[\App\Modules\Trade\Models\TradeListing::INTENT_OFFER] ?? 0)],
        ['route' => 'admin.trades.index', 'params' => ['intent' => \App\Modules\Trade\Models\TradeListing::INTENT_WANT], 'label' => 'Wants', 'active' => $intentTabActive && $shownIntent === \App\Modules\Trade\Models\TradeListing::INTENT_WANT, 'count' => (int) ($tradeCounts[\App\Modules\Trade\Models\TradeListing::INTENT_WANT] ?? 0)],
        ['route' => 'admin.trades.index', 'params' => ['state' => 'featured'], 'label' => 'Featured', 'active' => $onListings && $tradeState === 'featured', 'count' => $tradeFeaturedCount],
        ['route' => 'admin.trades.inquiries', 'params' => [], 'label' => 'Inquiries', 'active' => request()->routeIs('admin.trades.inquiries'), 'count' => $tradePendingInquiries],
        ['route' => 'admin.trades.sellers', 'params' => [], 'label' => 'Sellers', 'active' => request()->routeIs('admin.trades.sellers'), 'count' => null],
        ['route' => 'admin.trades.verifications', 'params' => [], 'label' => 'Verifications', 'active' => request()->routeIs('admin.trades.verifications'), 'count' => $tradePendingVerifications],
        ['route' => 'admin.trades.products', 'params' => [], 'label' => 'Products', 'active' => request()->routeIs('admin.trades.products'), 'count' => $tradeProducts],
        ['route' => 'admin.trades.escrow', 'params' => [], 'label' => 'Escrow', 'active' => request()->routeIs('admin.trades.escrow'), 'count' => $tradeOpenEscrow],
        ['route' => 'admin.trades.disputes', 'params' => [], 'label' => 'Disputes', 'active' => request()->routeIs('admin.trades.disputes'), 'count' => $tradeOpenDisputes],
        ['route' => 'admin.trades.tenders', 'params' => [], 'label' => 'Tenders', 'active' => request()->routeIs('admin.trades.tenders'), 'count' => $tradeLiveTenders],
        ['route' => 'admin.trades.risk', 'params' => [], 'label' => 'Risk', 'active' => request()->routeIs('admin.trades.risk'), 'count' => $tradeOpenRiskFlags],
        ['route' => 'admin.trades.sanctions', 'params' => [], 'label' => 'Sanctions', 'active' => request()->routeIs('admin.trades.sanctions'), 'count' => $tradePendingScreening],
        ['route' => 'admin.trades.quality', 'params' => [], 'label' => 'Quality', 'active' => request()->routeIs('admin.trades.quality'), 'count' => null],
        ['route' => 'admin.trades.fx', 'params' => [], 'label' => 'FX & e-sign', 'active' => request()->routeIs('admin.trades.fx'), 'count' => $tradeOpenSignatures],
        ['route' => 'admin.trades.audit', 'params' => [], 'label' => 'Audit', 'active' => request()->routeIs('admin.trades.audit'), 'count' => null],
        ['route' => 'admin.trades.categories', 'params' => [], 'label' => 'Categories', 'active' => request()->routeIs('admin.trades.categories'), 'count' => null],
        ['route' => 'admin.trades.reports', 'params' => [], 'label' => 'Reports', 'active' => request()->routeIs('admin.trades.reports'), 'count' => null],
        ['route' => 'admin.trades.analytics', 'params' => [], 'label' => 'Analytics', 'active' => request()->routeIs('admin.trades.analytics'), 'count' => null],
        ['route' => 'admin.trades.settings', 'params' => [], 'label' => 'Settings', 'active' => request()->routeIs('admin.trades.settings'), 'count' => null],
    ];
@endphp

<nav class="tabs" aria-label="Trade sections">
    @foreach ($tradeTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route'], $tab['params']) }}">
            {{ $tab['label'] }}
            @if ($tab['count'] !== null && (int) $tab['count'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['count']) }}</span>
            @endif
        </a>
    @endforeach
</nav>
