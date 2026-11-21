@extends('admin.layouts.app')

@section('title', 'HireMe requests')
@section('heading', 'HireMe')
@section('subheading', 'Every on-demand job, bid outcome, offer thread and escrow state')

@section('content')
    @include('admin.hireme.partials.tabs', ['stats' => $stats])

    <div class="stat-grid">
        <div class="stat is-amber">
            <span class="stat-label">Open requests</span>
            <span class="stat-value">{{ number_format($stats['open_requests']) }}</span>
            <span class="stat-hint">{{ number_format($stats['requests_today']) }} posted today</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Active jobs</span>
            <span class="stat-value">{{ number_format($stats['active_jobs']) }}</span>
            <span class="stat-hint">Assigned through in progress</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Disputed</span>
            <span class="stat-value">{{ number_format($stats['disputed_requests']) }}</span>
            <span class="stat-hint">Requests with an open dispute</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Completed</span>
            <span class="stat-value">{{ number_format($stats['completed_requests']) }}</span>
            <span class="stat-hint">{{ number_format($stats['cancelled_requests']) }} cancelled · {{ number_format($stats['expired_requests']) }} expired</span>
        </div>
        <div class="stat">
            <span class="stat-label">Escrow held</span>
            <span class="stat-value">{{ number_format($stats['escrow_held']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.hire_me.currency', 'MMK')) }} on active jobs</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Outstanding</span>
            <span class="stat-value">{{ number_format($stats['outstanding']) }}</span>
            <span class="stat-hint">{{ number_format($stats['open_invoices']) }} open invoices</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Collected</span>
            <span class="stat-value">{{ number_format($stats['gross_collected']) }}</span>
            <span class="stat-hint">Lifetime settled</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Commission</span>
            <span class="stat-value">{{ number_format($stats['commission_earned']) }}</span>
            <span class="stat-hint">{{ number_format($stats['commission_pending']) }} pending</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Request history</h2>
            <div style="display:flex;gap:8px;">
                <a class="btn btn-sm" href="{{ route('admin.hireme.offers.index') }}">Offers</a>
                <a class="btn btn-sm" href="{{ route('admin.hireme.sessions.index') }}">Sessions</a>
                <a class="btn btn-sm" href="{{ route('admin.hireme.invoices.index') }}">Invoices</a>
                <a class="btn btn-sm" href="{{ route('admin.hireme.requests.export', request()->query()) }}">Export CSV</a>
            </div>
        </div>
        <form class="filters" method="GET" action="{{ route('admin.hireme.requests.index') }}">
            <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Code, title, address, customer or professional">
            <select class="select" name="status" onchange="this.form.submit()">
                <option value="">All statuses</option>
                @foreach (\App\Modules\HireMe\Models\HireServiceRequest::STATUSES as $option)
                    <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst(str_replace('_', ' ', $option)) }}</option>
                @endforeach
            </select>
            <select class="select" name="payment" onchange="this.form.submit()">
                <option value="">All payments</option>
                @foreach (\App\Modules\HireMe\Models\HireServiceRequest::PAYMENT_STATUSES as $option)
                    <option value="{{ $option }}" @selected($payment === $option)>{{ ucfirst($option) }}</option>
                @endforeach
            </select>
            <select class="select" name="profession" onchange="this.form.submit()">
                <option value="">All professions</option>
                @foreach ($professions as $option)
                    <option value="{{ $option->code }}" @selected($profession === $option->code)>{{ $option->name_en }}</option>
                @endforeach
            </select>
            <input class="input" type="date" name="from" value="{{ $filters['from'] }}" aria-label="From date">
            <input class="input" type="date" name="to" value="{{ $filters['to'] }}" aria-label="To date">
            <button class="btn" type="submit">Filter</button>
            <a class="btn btn-muted" href="{{ route('admin.hireme.requests.index') }}">Reset</a>
        </form>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Request</th>
                        <th>Customer</th>
                        <th>Professional</th>
                        <th class="num">Agreed</th>
                        <th class="num">Offers</th>
                        <th class="num">Sessions</th>
                        <th class="num">Invoices</th>
                        <th>Payment</th>
                        <th>Status</th>
                        <th>Created</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($requests as $serviceRequest)
                        <tr>
                            <td>
                                <a class="mono" href="{{ route('admin.hireme.requests.show', $serviceRequest) }}">{{ $serviceRequest->code }}</a>
                                <div class="cell-sub">{{ $serviceRequest->title }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $serviceRequest->customer?->displayName() ?? 'Deleted customer' }}</div>
                                <div class="cell-sub mono">{{ $serviceRequest->customer?->phone }}</div>
                            </td>
                            <td>
                                @if ($serviceRequest->professional)
                                    <div class="cell-main">{{ $serviceRequest->professional->displayName() }}</div>
                                    <div class="cell-sub">{{ ucfirst(str_replace('_', ' ', $serviceRequest->profession)) }}</div>
                                @else
                                    <span class="badge is-amber">Unassigned</span>
                                @endif
                            </td>
                            <td class="num">{{ $serviceRequest->agreed_amount ? number_format($serviceRequest->agreed_amount) : '—' }}</td>
                            <td class="num">{{ number_format($serviceRequest->offers_count) }}</td>
                            <td class="num">{{ number_format($serviceRequest->sessions_count) }}</td>
                            <td class="num">{{ number_format($serviceRequest->invoices_count) }}</td>
                            <td>
                                <span class="badge {{ $serviceRequest->payment_status === 'paid' ? 'is-green' : ($serviceRequest->payment_status === 'held' ? 'is-amber' : 'is-gray') }}">
                                    {{ ucfirst($serviceRequest->payment_status) }}
                                </span>
                            </td>
                            <td><span class="badge is-gray">{{ ucfirst(str_replace('_', ' ', $serviceRequest->status)) }}</span></td>
                            <td class="cell-sub">{{ $serviceRequest->created_at?->format('M j, Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="10" class="empty">No requests match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $requests])
        </div>
    </section>
@endsection
