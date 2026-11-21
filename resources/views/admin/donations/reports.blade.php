@extends('admin.layouts.app')

@section('title', 'Donation reports')
@section('heading', 'Donations')
@section('subheading', 'Giving volume, campaign performance and refunds for the selected window')

@section('content')
    @php($currency = config('atutu.donations.currency', 'MMK'))

    @include('admin.donations.partials.tabs')

    <section class="panel">
        <div class="panel-body">
            <form class="filters" method="GET" action="{{ route('admin.donations.reports') }}">
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Apply</button>
                <a class="btn btn-muted" href="{{ route('admin.donations.reports') }}">Last 30 days</a>
                <span class="cell-sub">{{ $from->format('M j, Y') }} – {{ $to->format('M j, Y') }}</span>
            </form>
        </div>
    </section>

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Raised</span>
            <span class="stat-value">{{ number_format($stats['raised']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} completed in this window</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Donations</span>
            <span class="stat-value">{{ number_format($stats['donations']) }}</span>
            <span class="stat-hint">{{ number_format($stats['donors']) }} unique donors</span>
        </div>
        <div class="stat">
            <span class="stat-label">Average gift</span>
            <span class="stat-value">{{ number_format($stats['average']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} per donation</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Refunded</span>
            <span class="stat-value">{{ number_format($stats['refunded']) }}</span>
            <span class="stat-hint">{{ number_format($stats['refunded_count']) }} donations reversed</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Recurring active</span>
            <span class="stat-value">{{ number_format($stats['recurring_active']) }}</span>
            <span class="stat-hint">Schedules running now</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Amount raised per day</h2>
                <span class="badge is-gray">{{ \App\Modules\Wallet\Support\Money::label($currency) }}</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $amountSeries, 'label' => 'Amount raised ('.$currency.')'])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Donations per day</h2>
                <span class="badge is-gray">Receipts</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $donationSeries, 'label' => 'Donations'])
            </div>
        </section>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Top campaigns</h2>
                <span class="cell-sub">Raised in this window</span>
            </div>
            @include('admin.partials.bar-list', ['items' => $topCampaigns])
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Raised by category</h2>
                <span class="cell-sub">{{ \App\Modules\Wallet\Support\Money::label($currency) }} in this window</span>
            </div>
            @include('admin.partials.bar-list', ['items' => $categoryTotals])
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Exports</h2>
        </div>
        <div class="panel-body" style="display:flex;gap:8px;flex-wrap:wrap;">
            <a class="btn btn-sm" href="{{ route('admin.donations.export', request()->query()) }}">Donations CSV</a>
            <a class="btn btn-sm btn-muted" href="{{ route('admin.donations.campaigns.export', request()->query()) }}">Campaigns CSV</a>
        </div>
    </section>
@endsection
