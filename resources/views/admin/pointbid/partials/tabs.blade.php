@php
    $pointBidOpenAuctions = \App\Modules\PointBid\Models\PointBidAuction::query()
        ->where('status', \App\Modules\PointBid\Models\PointBidAuction::STATUS_OPEN)
        ->count();
    $pointBidAwaitingDeals = \App\Modules\PointBid\Models\PointBidPrivateTransaction::query()
        ->where('status', \App\Modules\PointBid\Models\PointBidPrivateTransaction::STATUS_AWAITING)
        ->count();

    $pointBidTabs = [
        ['route' => 'admin.pointbid.index', 'label' => 'Overview', 'active' => request()->routeIs('admin.pointbid.index'), 'count' => null],
        ['route' => 'admin.pointbid.auctions', 'label' => 'Auctions', 'active' => request()->routeIs(['admin.pointbid.auctions', 'admin.pointbid.auctions.show']), 'count' => $pointBidOpenAuctions],
        ['route' => 'admin.pointbid.deals', 'label' => 'Private deals', 'active' => request()->routeIs(['admin.pointbid.deals', 'admin.pointbid.deals.show']), 'count' => $pointBidAwaitingDeals],
        ['route' => 'admin.pointbid.leaderboard', 'label' => 'Leaderboard', 'active' => request()->routeIs('admin.pointbid.leaderboard'), 'count' => null],
    ];
@endphp

<nav class="tabs" aria-label="PointBid sections">
    @foreach ($pointBidTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route']) }}">
            {{ $tab['label'] }}
            @if ($tab['count'] !== null && (int) $tab['count'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['count']) }}</span>
            @endif
        </a>
    @endforeach
</nav>
