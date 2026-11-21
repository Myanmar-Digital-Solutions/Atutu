@extends('admin.layouts.app')

@section('title', 'HireMe invoices')
@section('heading', 'HireMe')
@section('subheading', 'Billing, commission, payouts and collection health')

@section('content')
    @include('admin.hireme.partials.tabs', ['stats' => $stats])

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Invoices</span>
            <span class="stat-value">{{ number_format($stats['invoices_total']) }}</span>
            <span class="stat-hint">{{ number_format($stats['paid_invoices']) }} paid · {{ number_format($stats['void_invoices']) }} void</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Open</span>
            <span class="stat-value">{{ number_format($stats['open_invoices']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::format($stats['outstanding'], config('atutu.hire_me.currency', 'MMK')) }} outstanding</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Overdue</span>
            <span class="stat-value">{{ number_format($stats['overdue_invoices']) }}</span>
            <span class="stat-hint">Past due date</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Disputed</span>
            <span class="stat-value">{{ number_format($stats['disputed_invoices']) }}</span>
            <span class="stat-hint">Needs resolution</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Collected</span>
            <span class="stat-value">{{ number_format($stats['gross_collected']) }}</span>
            <span class="stat-hint">{{ number_format($stats['payouts']) }} paid out</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Commission</span>
            <span class="stat-value">{{ number_format($stats['commission_earned']) }}</span>
            <span class="stat-hint">{{ number_format($stats['commission_pending']) }} pending</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Invoice history</h2>
            <div style="display:flex;gap:8px;">
                <a class="btn btn-sm" href="{{ route('admin.hireme.disputes.index') }}">Disputes</a>
                <a class="btn btn-sm" href="{{ route('admin.hireme.invoices.export', request()->query()) }}">Export CSV</a>
            </div>
        </div>
        <form class="filters" method="GET" action="{{ route('admin.hireme.invoices.index') }}">
            <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Invoice number, request, customer or professional">
            <select class="select" name="status" onchange="this.form.submit()">
                <option value="">All statuses</option>
                @foreach (\App\Modules\HireMe\Models\HireInvoice::STATUSES as $option)
                    <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst(str_replace('_', ' ', $option)) }}</option>
                @endforeach
            </select>
            <select class="select" name="coverage" onchange="this.form.submit()">
                <option value="">All coverage</option>
                @foreach (['open' => 'Open', 'overdue' => 'Overdue', 'disputed' => 'Disputed', 'commission_pending' => 'Commission pending', 'paid' => 'Paid', 'void' => 'Void'] as $value => $label)
                    <option value="{{ $value }}" @selected($coverage === $value)>{{ $label }}</option>
                @endforeach
            </select>
            <input class="input" type="date" name="from" value="{{ request('from') }}" aria-label="From date">
            <input class="input" type="date" name="to" value="{{ request('to') }}" aria-label="To date">
            <button class="btn" type="submit">Filter</button>
            <a class="btn btn-muted" href="{{ route('admin.hireme.invoices.index') }}">Reset</a>
        </form>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Invoice</th>
                        <th>Request</th>
                        <th>Customer</th>
                        <th>Professional</th>
                        <th class="num">Total</th>
                        <th class="num">Fee</th>
                        <th class="num">Payout</th>
                        <th>Commission</th>
                        <th>Status</th>
                        <th>Due</th>
                        <th>Paid</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($invoices as $invoice)
                        @php
                            $invoiceBadge = match ($invoice->status) {
                                \App\Modules\HireMe\Models\HireInvoice::STATUS_PAID => 'is-green',
                                \App\Modules\HireMe\Models\HireInvoice::STATUS_PAYMENT_SENT,
                                \App\Modules\HireMe\Models\HireInvoice::STATUS_ISSUED => 'is-amber',
                                \App\Modules\HireMe\Models\HireInvoice::STATUS_OVERDUE,
                                \App\Modules\HireMe\Models\HireInvoice::STATUS_DISPUTED => 'is-red',
                                default => 'is-gray',
                            };
                            $commissionBadge = match ($invoice->commission_status) {
                                \App\Modules\HireMe\Models\HireInvoice::COMMISSION_COLLECTED => 'is-green',
                                \App\Modules\HireMe\Models\HireInvoice::COMMISSION_PENDING => 'is-amber',
                                default => 'is-gray',
                            };
                        @endphp
                        <tr>
                            <td>
                                <a class="mono" href="{{ route('admin.hireme.invoices.show', $invoice) }}">{{ $invoice->number }}</a>
                                <div class="cell-sub">#{{ $invoice->sequence }} · {{ $invoice->settlement_plan ? ucfirst(str_replace('_', ' ', $invoice->settlement_plan)) : '—' }}</div>
                            </td>
                            <td>
                                @if ($invoice->serviceRequest)
                                    <a class="mono" href="{{ route('admin.hireme.requests.show', $invoice->serviceRequest) }}">{{ $invoice->serviceRequest->code }}</a>
                                    <div class="cell-sub">{{ $invoice->serviceRequest->title }}</div>
                                @else
                                    <span class="cell-sub">—</span>
                                @endif
                            </td>
                            <td>
                                <div class="cell-main">{{ $invoice->customer?->displayName() ?? 'Deleted customer' }}</div>
                                <div class="cell-sub mono">{{ $invoice->customer?->phone }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $invoice->professional?->displayName() ?? 'Deleted professional' }}</div>
                                <div class="cell-sub mono">{{ $invoice->professional?->phone }}</div>
                            </td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format($invoice->total, $invoice->currency) }}</td>
                            <td class="num">{{ number_format($invoice->platform_fee) }}</td>
                            <td class="num">{{ number_format($invoice->professional_payout) }}</td>
                            <td>
                                <span class="badge {{ $commissionBadge }}">{{ ucfirst($invoice->commission_status) }}</span>
                                <div class="cell-sub">{{ number_format($invoice->commission_bps / 100, 2) }}%</div>
                            </td>
                            <td><span class="badge {{ $invoiceBadge }}">{{ ucfirst(str_replace('_', ' ', $invoice->status)) }}</span></td>
                            <td class="cell-sub">{{ $invoice->due_at?->format('M j, Y') ?? '—' }}</td>
                            <td class="cell-sub">{{ $invoice->paid_at?->format('M j, Y H:i') ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="11" class="empty">No invoices match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $invoices])
        </div>
    </section>
@endsection
