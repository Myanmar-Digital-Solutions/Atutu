@extends('admin.layouts.app')

@section('title', 'Mingalarpar merchants')
@section('heading', 'Mingalarpar')
@section('subheading', 'Partner merchants publishing card discounts')

@section('content')
    @include('admin.mingalarpar.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Merchants</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All registered merchants</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Approved</span>
            <span class="stat-value">{{ number_format($stats['approved']) }}</span>
            <span class="stat-hint">Can publish offers</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Pending review</span>
            <span class="stat-value">{{ number_format($stats['pending']) }}</span>
            <span class="stat-hint">Awaiting approval</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Suspended</span>
            <span class="stat-value">{{ number_format($stats['suspended']) }}</span>
            <span class="stat-hint">Offers hidden from cardholders</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.mingalarpar.merchants') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Name, slug, email or phone">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    @foreach (\App\Modules\Mingalarpar\Models\MarketMerchant::STATUSES as $option)
                        <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected($sortKey === 'newest')>Newest first</option>
                    <option value="name" @selected($sortKey === 'name')>Name A–Z</option>
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== 'all' || $sortKey !== 'newest')
                    <a class="btn btn-muted" href="{{ route('admin.mingalarpar.merchants') }}">Reset</a>
                @endif
            </form>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Merchant</th>
                        <th>Owner</th>
                        <th class="num">Offers</th>
                        <th class="num">Redemptions</th>
                        <th>Status</th>
                        <th>Verification</th>
                        <th>Joined</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($merchants as $merchant)
                        <tr>
                            <td>
                                <a class="cell-main" href="{{ route('admin.mingalarpar.merchants.show', $merchant) }}">
                                    {{ $merchant->name }}
                                </a>
                                @if ($merchant->is_featured)
                                    <span class="badge is-violet">Featured</span>
                                @endif
                                <div class="cell-sub mono">{{ $merchant->slug }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $merchant->owner?->displayName() ?? 'Unknown' }}</div>
                                <div class="cell-sub mono">{{ $merchant->phone ?? $merchant->owner?->phone }}</div>
                            </td>
                            <td class="num">{{ number_format($merchant->offers_count) }}</td>
                            <td class="num">{{ number_format($merchant->redemptions_count) }}</td>
                            <td>
                                <span class="badge {{ match ($merchant->status) {
                                    'approved' => 'is-green',
                                    'pending' => 'is-amber',
                                    'suspended', 'rejected' => 'is-red',
                                    default => 'is-gray',
                                } }}">{{ ucfirst($merchant->status) }}</span>
                            </td>
                            <td>
                                <span class="badge {{ $merchant->verification_status === 'verified' ? 'is-green' : 'is-gray' }}">
                                    {{ ucfirst($merchant->verification_status) }}
                                </span>
                            </td>
                            <td class="cell-sub">{{ $merchant->created_at?->format('M j, Y') }}</td>
                            <td>
                                <div style="display:flex;gap:6px;flex-wrap:wrap;">
                                    <a class="btn btn-sm btn-muted" href="{{ route('admin.mingalarpar.merchants.show', $merchant) }}">Review</a>
                                    @if ($merchant->status === \App\Modules\Mingalarpar\Models\MarketMerchant::STATUS_PENDING)
                                        <form method="POST" action="{{ route('admin.mingalarpar.merchants.approve', $merchant) }}">
                                            @csrf
                                            <button class="btn btn-sm" type="submit">Approve</button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No merchants match these filters.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $merchants])
        </div>
    </section>
@endsection
