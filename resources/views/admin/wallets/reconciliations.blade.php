@extends('admin.layouts.app')

@section('title', 'Reconciliation')
@section('heading', 'Wallets')
@section('subheading', 'Provider settlements matched against the wallet ledger')

@section('content')
    @include('admin.wallets.partials.tabs')

    @if (session('error'))
        <div class="flash is-error" role="alert">{{ session('error') }}</div>
    @endif

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Providers</span>
            <span class="stat-value">{{ number_format($stats['providers']) }}</span>
            <span class="stat-hint">Gateways with settlements</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Matched</span>
            <span class="stat-value">{{ number_format($stats['matched']) }}</span>
            <span class="stat-hint">Reported equals ledger</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Variance</span>
            <span class="stat-value">{{ number_format($stats['variance']) }}</span>
            <span class="stat-hint">Providers needing review</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Net variance</span>
            <span class="stat-value">{{ number_format($stats['net_variance']) }}</span>
            <span class="stat-hint">Reported minus ledger</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2>Current position</h2>
            <form method="POST" action="{{ route('admin.wallets.reconciliations.run') }}">
                @csrf
                <button class="btn" type="submit">Run reconciliation</button>
            </form>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Provider</th>
                        <th class="num">Reported</th>
                        <th class="num">Ledger</th>
                        <th class="num">Variance</th>
                        <th class="num">Payments</th>
                        <th>Status</th>
                        <th>Checked</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($current as $row)
                        <tr>
                            <td class="cell-main mono">{{ $row->provider }}</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format($row->provider_amount, $row->currency) }}</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format($row->ledger_amount, $row->currency) }}</td>
                            <td class="num"><strong>{{ number_format($row->variance) }}</strong></td>
                            <td class="num">{{ number_format($row->payment_count) }}</td>
                            <td>
                                <span class="badge {{ $row->isMatched() ? 'is-green' : 'is-amber' }}">{{ $row->status }}</span>
                            </td>
                            <td class="cell-sub">{{ optional($row->reconciled_at)->format('Y-m-d H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No reconciliation yet. Run one to snapshot provider settlements.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.wallets.reconciliations.index') }}">
                <select class="input" name="provider">
                    <option value="">All providers</option>
                    @foreach ($providers as $name)
                        <option value="{{ $name }}" @selected($provider === $name)>{{ $name }}</option>
                    @endforeach
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($provider !== '')
                    <a class="btn btn-muted" href="{{ route('admin.wallets.reconciliations.index') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">Read-only history · newest 200</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Provider</th>
                        <th class="num">Reported</th>
                        <th class="num">Ledger</th>
                        <th class="num">Variance</th>
                        <th>Status</th>
                        <th>Contra account</th>
                        <th>Checked</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $row)
                        <tr>
                            <td class="cell-main mono">{{ $row->provider }}</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format($row->provider_amount, $row->currency) }}</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format($row->ledger_amount, $row->currency) }}</td>
                            <td class="num"><strong>{{ number_format($row->variance) }}</strong></td>
                            <td>
                                <span class="badge {{ $row->isMatched() ? 'is-green' : 'is-amber' }}">{{ $row->status }}</span>
                            </td>
                            <td class="cell-sub mono">{{ $row->details['contra_code'] ?? '—' }}</td>
                            <td class="cell-sub">{{ optional($row->reconciled_at)->format('Y-m-d H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No reconciliation history.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection