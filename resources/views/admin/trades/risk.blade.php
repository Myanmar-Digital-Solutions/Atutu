@extends('admin.layouts.app')

@section('title', 'Trade risk queue')
@section('heading', 'Trade')
@section('subheading', 'Transaction risk signals awaiting compliance review')

@section('content')
    @include('admin.trades.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-amber">
            <span class="stat-label">Open flags</span>
            <span class="stat-value">{{ number_format($stats['open']) }}</span>
            <span class="stat-hint">Across all signals</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Critical</span>
            <span class="stat-value">{{ number_format($stats['critical']) }}</span>
            <span class="stat-hint">Sanctions or confirmed risk</span>
        </div>
        <div class="stat">
            <span class="stat-label">High severity</span>
            <span class="stat-value">{{ number_format($stats['high']) }}</span>
            <span class="stat-hint">High-value or screening</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Confirmed today</span>
            <span class="stat-value">{{ number_format($stats['confirmed_today']) }}</span>
            <span class="stat-hint">Resolved as confirmed</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.trades.risk') }}">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    @foreach (\App\Modules\Trade\Models\TradeRiskFlag::STATUSES as $option)
                        <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <select class="select" name="severity" onchange="this.form.submit()">
                    <option value="all" @selected($severity === 'all')>All severities</option>
                    @foreach (\App\Modules\Trade\Models\TradeRiskFlag::SEVERITIES as $option)
                        <option value="{{ $option }}" @selected($severity === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <select class="select" name="signal" onchange="this.form.submit()">
                    <option value="all" @selected($signal === 'all')>All signals</option>
                    @foreach (\App\Modules\Trade\Models\TradeRiskFlag::SIGNALS as $option)
                        <option value="{{ $option }}" @selected($signal === $option)>{{ ucfirst(str_replace('_', ' ', $option)) }}</option>
                    @endforeach
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($status !== 'open' || $severity !== 'all' || $signal !== 'all')
                    <a class="btn btn-muted" href="{{ route('admin.trades.risk') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($flags->total()) }} flags</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Signal</th>
                        <th>Subject</th>
                        <th>Organization</th>
                        <th>Severity</th>
                        <th>Details</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($flags as $flag)
                        <tr>
                            <td>
                                <div class="cell-main">{{ ucfirst(str_replace('_', ' ', $flag->signal)) }}</div>
                                <div class="cell-sub">#{{ $flag->id }} · {{ optional($flag->created_at)->format('M j, Y H:i') }}</div>
                            </td>
                            <td class="cell-sub">{{ class_basename($flag->subject_type) }} #{{ $flag->subject_id }}</td>
                            <td class="cell-sub">{{ $flag->organization?->name ?? '—' }}</td>
                            <td>
                                @php
                                    $severityBadge = match ($flag->severity) {
                                        \App\Modules\Trade\Models\TradeRiskFlag::SEVERITY_CRITICAL => 'is-red',
                                        \App\Modules\Trade\Models\TradeRiskFlag::SEVERITY_HIGH => 'is-amber',
                                        \App\Modules\Trade\Models\TradeRiskFlag::SEVERITY_MEDIUM => 'is-gray',
                                        default => 'is-green',
                                    };
                                @endphp
                                <span class="badge {{ $severityBadge }}">{{ ucfirst($flag->severity) }}</span>
                            </td>
                            <td class="cell-sub">
                                @foreach ((array) $flag->details as $key => $value)
                                    <div>{{ $key }}: {{ is_scalar($value) ? $value : json_encode($value) }}</div>
                                @endforeach
                            </td>
                            <td>
                                <span class="badge {{ $flag->status === 'open' ? 'is-amber' : ($flag->status === 'confirmed' ? 'is-red' : 'is-green') }}">
                                    {{ ucfirst($flag->status) }}
                                </span>
                                @if ($flag->resolution_note)
                                    <div class="cell-sub">{{ $flag->resolution_note }}</div>
                                @endif
                            </td>
                            <td>
                                @if ($flag->isOpen())
                                    <form method="POST" action="{{ route('admin.trades.risk.resolve', $flag) }}">
                                        @csrf
                                        <input class="input" type="text" name="note" placeholder="Note" maxlength="500">
                                        <div class="cell-sub" style="margin-top:.35rem">
                                            <button class="btn btn-muted" type="submit" name="status" value="cleared">Clear</button>
                                            <button class="btn btn-muted" type="submit" name="status" value="confirmed">Confirm</button>
                                        </div>
                                    </form>
                                @else
                                    <span class="cell-sub">{{ optional($flag->resolved_at)->format('M j, Y') ?? '—' }}</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No risk flags match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $flags])
        </div>
    </section>
@endsection
