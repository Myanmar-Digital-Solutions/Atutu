@extends('admin.layouts.app')

@php
    $money = fn (?int $value): string => \App\Modules\Wallet\Support\Money::format((int) $value, $currency);
@endphp

@section('title', 'Cloud storage revenue')
@section('heading', 'Cloud storage')
@section('subheading', 'What the locker earns, split by pack and by per-gigabyte purchase')

@section('content')
    @include('admin.cloud.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-violet">
            <span class="stat-label">Lifetime revenue</span>
            <span class="stat-value">{{ number_format($stats['revenue']) }}</span>
            <span class="stat-hint">{{ $currency }} charged to wallets</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Purchases</span>
            <span class="stat-value">{{ number_format($stats['purchases']) }}</span>
            <span class="stat-hint">Charged windows, grants excluded</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Average paid</span>
            <span class="stat-value">{{ number_format($stats['avg']) }}</span>
            <span class="stat-hint">{{ $currency }} per purchase</span>
        </div>
        <div class="stat">
            <span class="stat-label">Gigabytes sold</span>
            <span class="stat-value">{{ number_format($stats['gb']) }}</span>
            <span class="stat-hint">Across every charged window</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Revenue trend</h2>
            <form class="filters" method="GET" action="{{ route('admin.cloud.revenue') }}">
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Apply</button>
                @if (request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.cloud.revenue') }}">Reset</a>
                @endif
            </form>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $series, 'label' => 'Storage revenue'])
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Charged by pack</h2>
            <span class="help">A purchase with no pack was bought by the gigabyte from the storage screen.</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>What was bought</th>
                        <th class="num">Purchases</th>
                        <th class="num">Revenue</th>
                        <th class="num">Share</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($byPlan as $row)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $row->name }}</div>
                            </td>
                            <td class="num">{{ number_format((int) $row->total) }}</td>
                            <td class="num">{{ $money((int) $row->revenue) }}</td>
                            <td class="num">
                                {{ $revenueTotal > 0 ? number_format((int) $row->revenue / $revenueTotal * 100, 1) : '0.0' }}%
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="empty">No storage has been paid for yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
