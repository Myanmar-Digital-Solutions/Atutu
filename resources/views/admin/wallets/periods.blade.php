@extends('admin.layouts.app')

@section('title', 'Ledger periods')
@section('heading', 'Wallets')
@section('subheading', 'Trial balance and period close')

@section('content')
    @include('admin.wallets.partials.tabs')

    @if (session('error'))
        <div class="flash is-error" role="alert">{{ session('error') }}</div>
    @endif

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Closed periods</span>
            <span class="stat-value">{{ number_format($stats['closed']) }}</span>
            <span class="stat-hint">Trial balance netted to zero</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Unclosed</span>
            <span class="stat-value">{{ number_format($stats['variance']) }}</span>
            <span class="stat-hint">Periods with a variance</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Range trial balance</span>
            <span class="stat-value">{{ number_format($stats['trial_balance']) }}</span>
            <span class="stat-hint">Credits minus debits</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Range entries</span>
            <span class="stat-value">{{ number_format($stats['entries']) }}</span>
            <span class="stat-hint">Ledger legs in range</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2>Trial balance</h2>
            <form class="filters" method="GET" action="{{ route('admin.wallets.periods.index') }}">
                <input class="input" type="date" name="from" value="{{ $from->format('Y-m-d') }}">
                <input class="input" type="date" name="to" value="{{ $to->format('Y-m-d') }}">
                <button class="btn" type="submit">Calculate</button>
            </form>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th class="num">Credits</th>
                        <th class="num">Debits</th>
                        <th class="num">Trial balance</th>
                        <th class="num">Entries</th>
                        <th class="num">Wallets</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td class="num">{{ number_format($trial['total_credits']) }}</td>
                        <td class="num">{{ number_format($trial['total_debits']) }}</td>
                        <td class="num"><strong>{{ number_format($trial['trial_balance']) }}</strong></td>
                        <td class="num">{{ number_format($trial['entry_count']) }}</td>
                        <td class="num">{{ number_format($trial['wallet_count']) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2>Close a period</h2>
        </div>
        <form method="POST" action="{{ route('admin.wallets.periods.close') }}" class="filters" style="padding:1rem;">
            @csrf
            <input class="input" type="date" name="from" value="{{ old('from', $from->format('Y-m-d')) }}" required>
            <input class="input" type="date" name="to" value="{{ old('to', $to->format('Y-m-d')) }}" required>
            <input class="input" type="text" name="label" value="{{ old('label') }}" placeholder="Label (optional)">
            <button class="btn" type="submit">Close period</button>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2>Period history</h2>
            <span class="badge is-gray">Newest 100</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Label</th>
                        <th>Range</th>
                        <th class="num">Credits</th>
                        <th class="num">Debits</th>
                        <th class="num">Trial balance</th>
                        <th>Status</th>
                        <th>Closed</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $row)
                        <tr>
                            <td class="cell-main">{{ $row->label }}</td>
                            <td class="cell-sub">{{ $row->starts_at->format('Y-m-d') }} → {{ $row->ends_at->format('Y-m-d') }}</td>
                            <td class="num">{{ number_format($row->total_credits) }}</td>
                            <td class="num">{{ number_format($row->total_debits) }}</td>
                            <td class="num"><strong>{{ number_format($row->trial_balance) }}</strong></td>
                            <td><span class="badge {{ $row->isClosed() ? 'is-green' : 'is-amber' }}">{{ $row->status }}</span></td>
                            <td class="cell-sub">{{ optional($row->closed_at)->format('Y-m-d H:i') ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No periods closed yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection