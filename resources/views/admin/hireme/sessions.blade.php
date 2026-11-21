@extends('admin.layouts.app')

@section('title', 'HireMe sessions')
@section('heading', 'HireMe')
@section('subheading', 'Scheduled visits, live work, approvals, reworks and settlements')

@section('content')
    @include('admin.hireme.partials.tabs', ['stats' => ['sessions_awaiting_approval' => $stats['awaiting_approval']]])

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Sessions</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All time</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Scheduled</span>
            <span class="stat-value">{{ number_format($stats['scheduled']) }}</span>
            <span class="stat-hint">Upcoming visits</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Live</span>
            <span class="stat-value">{{ number_format($stats['live']) }}</span>
            <span class="stat-hint">In progress or rework</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Awaiting approval</span>
            <span class="stat-value">{{ number_format($stats['awaiting_approval']) }}</span>
            <span class="stat-hint">Work marked complete</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Awaiting payment</span>
            <span class="stat-value">{{ number_format($stats['awaiting_payment']) }}</span>
            <span class="stat-hint">Approved, not billed</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Settled</span>
            <span class="stat-value">{{ number_format($stats['settled']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::format($stats['value'], config('atutu.hire_me.currency', 'MMK')) }} billed value</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Missed</span>
            <span class="stat-value">{{ number_format($stats['missed']) }}</span>
            <span class="stat-hint">{{ number_format($stats['cancelled']) }} cancelled</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Session history</h2>
            <div style="display:flex;gap:8px;">
                <a class="btn btn-sm" href="{{ route('admin.hireme.requests.index') }}">Requests</a>
                <a class="btn btn-sm" href="{{ route('admin.hireme.invoices.index') }}">Invoices</a>
                <a class="btn btn-sm" href="{{ route('admin.hireme.sessions.export', request()->query()) }}">Export CSV</a>
            </div>
        </div>
        <form class="filters" method="GET" action="{{ route('admin.hireme.sessions.index') }}">
            <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Request code, title or professional">
            <input class="input" type="search" name="request" value="{{ $requestCode }}" placeholder="Request code">
            <select class="select" name="status" onchange="this.form.submit()">
                <option value="">All statuses</option>
                @foreach (\App\Modules\HireMe\Models\HireJobSession::STATUSES as $option)
                    <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst(str_replace('_', ' ', $option)) }}</option>
                @endforeach
            </select>
            <input class="input" type="date" name="from" value="{{ request('from') }}" aria-label="From date">
            <input class="input" type="date" name="to" value="{{ request('to') }}" aria-label="To date">
            <button class="btn" type="submit">Filter</button>
            <a class="btn btn-muted" href="{{ route('admin.hireme.sessions.index') }}">Reset</a>
        </form>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Session</th>
                        <th>Request</th>
                        <th>Professional</th>
                        <th>Scheduled</th>
                        <th>Status</th>
                        <th class="num">Hours</th>
                        <th class="num">Amount</th>
                        <th class="num">Reworks</th>
                        <th class="num">Invoices</th>
                        <th>Settled</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($sessions as $session)
                        @php
                            $sessionBadge = match ($session->status) {
                                \App\Modules\HireMe\Models\HireJobSession::STATUS_SETTLED,
                                \App\Modules\HireMe\Models\HireJobSession::STATUS_APPROVED => 'is-green',
                                \App\Modules\HireMe\Models\HireJobSession::STATUS_IN_PROGRESS => 'is-blue',
                                \App\Modules\HireMe\Models\HireJobSession::STATUS_WORK_COMPLETED,
                                \App\Modules\HireMe\Models\HireJobSession::STATUS_PAYMENT_PENDING => 'is-amber',
                                \App\Modules\HireMe\Models\HireJobSession::STATUS_REWORK_REQUESTED,
                                \App\Modules\HireMe\Models\HireJobSession::STATUS_MISSED => 'is-red',
                                default => 'is-gray',
                            };
                        @endphp
                        <tr>
                            <td>
                                <a class="mono" href="{{ route('admin.hireme.sessions.show', $session) }}">#{{ $session->sequence }}</a>
                                <div class="cell-sub">session #{{ $session->id }}</div>
                            </td>
                            <td>
                                @if ($session->request)
                                    <a class="mono" href="{{ route('admin.hireme.requests.show', $session->request) }}">{{ $session->request->code }}</a>
                                    <div class="cell-sub">{{ $session->request->title }}</div>
                                @else
                                    <span class="cell-sub">Deleted request</span>
                                @endif
                            </td>
                            <td>
                                @if ($session->professional)
                                    <div class="cell-main">{{ $session->professional->displayName() }}</div>
                                    <div class="cell-sub mono">{{ $session->professional->phone }}</div>
                                @else
                                    <span class="cell-sub">—</span>
                                @endif
                            </td>
                            <td class="cell-sub">
                                {{ $session->scheduled_start_at?->format('M j, Y H:i') ?? '—' }}
                                @if ($session->duration_minutes)
                                    <div class="cell-sub">{{ $session->duration_minutes }} min</div>
                                @endif
                            </td>
                            <td><span class="badge {{ $sessionBadge }}">{{ ucfirst(str_replace('_', ' ', $session->status)) }}</span></td>
                            <td class="num">{{ $session->hours_worked !== null ? number_format($session->hours_worked, 2) : '—' }}</td>
                            <td class="num">{{ $session->amount !== null ? number_format($session->amount) : '—' }}</td>
                            <td class="num">{{ (int) $session->rework_count }}</td>
                            <td class="num">{{ number_format((int) $session->invoices_count) }}</td>
                            <td class="cell-sub">{{ $session->settled_at?->format('M j, Y H:i') ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="10" class="empty">No sessions match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $sessions])
        </div>
    </section>
@endsection
