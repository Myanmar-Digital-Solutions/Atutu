@extends('admin.layouts.app')

@section('title', 'Mobile & Bills')
@section('heading', 'Mobile & Bills')
@section('subheading', 'Providers, packages, bill payments and wallet settlement')

@section('content')
    @include('admin.bills.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Providers</span>
            <span class="stat-value">{{ number_format($stats['providers']) }}</span>
            <span class="stat-hint">{{ number_format($stats['active_providers']) }} active</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Products</span>
            <span class="stat-value">{{ number_format($stats['products']) }}</span>
            <span class="stat-hint">{{ number_format($stats['active_products']) }} active</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Paid volume</span>
            <span class="stat-value">{{ number_format($stats['paid_total']) }}</span>
            <span class="stat-hint">{{ number_format($stats['payments']) }} payments all time</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Collected today</span>
            <span class="stat-value">{{ number_format($stats['paid_today']) }}</span>
            <span class="stat-hint">{{ number_format($stats['payments_today']) }} payments today</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Failed</span>
            <span class="stat-value">{{ number_format($stats['failed']) }}</span>
            <span class="stat-hint">Needs member retry</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Paid volume per day</h2>
            <div class="profile-actions">
                <a class="btn btn-sm" href="{{ route('admin.bills.providers') }}">Providers</a>
                <a class="btn btn-sm" href="{{ route('admin.bills.payments') }}">Payments</a>
            </div>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $series, 'label' => 'Paid volume'])
        </div>
    </section>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Providers by category</h2>
                <a class="btn btn-sm" href="{{ route('admin.bills.providers') }}">Manage</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Category</th>
                            <th class="num">Providers</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($categoryItems as $item)
                            <tr>
                                <td class="cell-main">{{ $item['label'] }}</td>
                                <td class="num">{{ number_format($item['total']) }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="2" class="empty">No categories configured.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Provider catalogue</h2>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Provider</th>
                            <th class="num">Products</th>
                            <th class="num">Payments</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($providers as $provider)
                            <tr>
                                <td>
                                    <div class="cell-main">{{ $provider->name }}</div>
                                    <div class="cell-sub">{{ $provider->categoryMeta()['label'] }} · {{ $provider->slug }}</div>
                                </td>
                                <td class="num">{{ number_format((int) $provider->products_count) }}</td>
                                <td class="num">{{ number_format((int) $provider->payments_count) }}</td>
                                <td>
                                    @if ($provider->is_active)
                                        <span class="badge is-green">Active</span>
                                    @else
                                        <span class="badge is-gray">Hidden</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="empty">No bill providers yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent payments</h2>
            <a class="btn btn-sm" href="{{ route('admin.bills.payments') }}">View all</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Reference</th>
                        <th>Member</th>
                        <th>Provider</th>
                        <th>Kind</th>
                        <th class="num">Total</th>
                        <th>Status</th>
                        <th>Paid</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($recentPayments as $payment)
                        <tr>
                            <td class="mono">{{ $payment->reference }}</td>
                            <td>
                                <div class="cell-main">{{ $payment->user?->displayName() ?? '—' }}</div>
                                <div class="cell-sub mono">{{ $payment->user?->phone }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $payment->provider?->name ?? '—' }}</div>
                                <div class="cell-sub">{{ $payment->product?->name ?? ucfirst($payment->kind) }}</div>
                            </td>
                            <td class="cell-sub">{{ ucfirst($payment->kind) }}</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format($payment->total, $payment->currency) }}</td>
                            <td>
                                @php
                                    $tone = match ($payment->status) {
                                        \App\Modules\Bills\Models\BillPayment::STATUS_PAID => 'is-green',
                                        \App\Modules\Bills\Models\BillPayment::STATUS_FAILED => 'is-red',
                                        default => 'is-amber',
                                    };
                                @endphp
                                <span class="badge {{ $tone }}">{{ ucfirst($payment->status) }}</span>
                            </td>
                            <td class="cell-sub">{{ $payment->paid_at?->format('M j, Y H:i') ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No bill payments yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
