@extends('admin.layouts.app')

@section('title', 'Market price alerts')
@section('heading', 'Market prices · Alerts')
@section('subheading', 'Members watching an item for a price move')

@section('content')
    @include('admin.market-prices.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Alerts</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">{{ number_format($stats['active']) }} active</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Subscribers</span>
            <span class="stat-value">{{ number_format($stats['subscribers']) }}</span>
            <span class="stat-hint">Members with an alert</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Watched items</span>
            <span class="stat-value">{{ number_format($stats['items']) }}</span>
            <span class="stat-hint">Distinct catalogue items</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Notifications sent</span>
            <span class="stat-value">{{ number_format($stats['notified']) }}</span>
            <span class="stat-hint">Alerts that have fired</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.prices.alerts') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search item name or keyword">
                <select class="select" name="region" onchange="this.form.submit()">
                    <option value="">All regions</option>
                    @foreach ($regions as $row)
                        <option value="{{ $row['key'] }}" @selected($region === $row['key'])>{{ $row['name'] }}</option>
                    @endforeach
                    <option value="all" @selected($region === 'all')>All regions (any)</option>
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $region !== '')
                    <a class="btn btn-muted" href="{{ route('admin.prices.alerts') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($alerts->total()) }} alerts</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Member</th>
                        <th>Item</th>
                        <th>Region</th>
                        <th>Trigger</th>
                        <th>Last notified</th>
                        <th>Status</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($alerts as $alert)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $alert->user?->name ?? '—' }}</div>
                                <div class="cell-sub">{{ $alert->user?->phone ?? $alert->user_id }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $alert->item?->name ?? '—' }}</div>
                                <div class="cell-sub">{{ $alert->item?->category?->name }}</div>
                            </td>
                            <td>
                                @if ($alert->region === \App\Modules\MarketPrices\Models\MarketPriceAlert::REGION_ALL)
                                    <span class="badge is-gray">Any region</span>
                                @else
                                    {{ collect($regions)->firstWhere('key', $alert->region)['name'] ?? $alert->region }}
                                @endif
                            </td>
                            <td>
                                <div class="cell-main">
                                    @if ($alert->direction === \App\Modules\MarketPrices\Models\MarketPriceAlert::DIRECTION_UP)
                                        Price up
                                    @elseif ($alert->direction === \App\Modules\MarketPrices\Models\MarketPriceAlert::DIRECTION_DOWN)
                                        Price down
                                    @else
                                        Any change
                                    @endif
                                </div>
                                <div class="cell-sub">by {{ number_format($alert->threshold_percent, 1) }}% or more</div>
                            </td>
                            <td>
                                @if ($alert->last_notified_at)
                                    <div class="cell-main">{{ $alert->last_notified_at->format('j M Y') }}</div>
                                    <div class="cell-sub">{{ $alert->last_notified_at->format('H:i') }}</div>
                                @else
                                    <span class="cell-sub">Never</span>
                                @endif
                            </td>
                            <td>
                                <span class="badge {{ $alert->is_active ? 'is-green' : 'is-gray' }}">{{ $alert->is_active ? 'Active' : 'Paused' }}</span>
                            </td>
                            <td class="row-actions">
                                <form method="POST" action="{{ route('admin.prices.alerts.destroy', $alert) }}" onsubmit="return confirm('Remove this member’s price alert?')">
                                    @csrf
                                    @method('DELETE')
                                    <button class="btn btn-sm btn-muted" type="submit">Remove</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="cell-sub">No price alerts yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $alerts])
        </div>
    </section>
@endsection
