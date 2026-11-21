@extends('admin.layouts.app')

@section('title', 'HireMe disputes')
@section('heading', 'HireMe')
@section('subheading', 'Every invoice under dispute and its resolution path')

@section('content')
    @include('admin.hireme.partials.tabs', ['stats' => $stats])

    <div class="stat-grid">
        <div class="stat is-red">
            <span class="stat-label">Open disputes</span>
            <span class="stat-value">{{ number_format($stats['disputed_invoices']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::format($disputedTotal, config('atutu.hire_me.currency', 'MMK')) }} in dispute</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Resolved</span>
            <span class="stat-value">{{ number_format($resolvedCount) }}</span>
            <span class="stat-hint">Paid or voided after a dispute</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Overdue</span>
            <span class="stat-value">{{ number_format($stats['overdue_invoices']) }}</span>
            <span class="stat-hint">Across all invoices</span>
        </div>
        <div class="stat">
            <span class="stat-label">Outstanding</span>
            <span class="stat-value">{{ number_format($stats['outstanding']) }}</span>
            <span class="stat-hint">Issued, sent or overdue</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Dispute queue</h2>
            <div style="display:flex;gap:8px;">
                <a class="btn btn-sm" href="{{ route('admin.hireme.invoices.index') }}">All invoices</a>
            </div>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Invoice</th>
                        <th>Request</th>
                        <th>Customer</th>
                        <th>Professional</th>
                        <th class="num">Total</th>
                        <th>Status</th>
                        <th>Disputed at</th>
                        <th>Paid at</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($invoices as $invoice)
                        @php
                            $invoiceBadge = match ($invoice->status) {
                                \App\Modules\HireMe\Models\HireInvoice::STATUS_PAID => 'is-green',
                                \App\Modules\HireMe\Models\HireInvoice::STATUS_DISPUTED => 'is-red',
                                \App\Modules\HireMe\Models\HireInvoice::STATUS_VOID => 'is-gray',
                                default => 'is-amber',
                            };
                        @endphp
                        <tr>
                            <td>
                                <a class="mono" href="{{ route('admin.hireme.invoices.show', $invoice) }}">{{ $invoice->number }}</a>
                                <div class="cell-sub">{{ $invoice->commission_status }}</div>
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
                            <td><span class="badge {{ $invoiceBadge }}">{{ ucfirst(str_replace('_', ' ', $invoice->status)) }}</span></td>
                            <td class="cell-sub">{{ $invoice->disputed_at?->format('M j, Y H:i') ?? '—' }}</td>
                            <td class="cell-sub">{{ $invoice->paid_at?->format('M j, Y H:i') ?? '—' }}</td>
                            <td>
                                @if ($invoice->status === \App\Modules\HireMe\Models\HireInvoice::STATUS_DISPUTED)
                                    <div class="row-actions">
                                        <form method="POST" action="{{ route('admin.hireme.invoices.settle', $invoice) }}" onsubmit="return confirm('Release this invoice and record the professional payout?');">
                                            @csrf
                                            <button class="btn btn-sm btn-primary" type="submit">Release</button>
                                        </form>
                                        <details class="quick-actions">
                                            <summary class="btn btn-sm">More</summary>
                                            <div class="quick-actions-body">
                                                <form method="POST" action="{{ route('admin.hireme.invoices.refund', $invoice) }}" onsubmit="return confirm('Refund this invoice, reverse any wallet capture and cancel its sessions?');">
                                                    @csrf
                                                    <input class="input" type="text" name="reason" maxlength="500" placeholder="Refund reason" required>
                                                    <button class="btn btn-sm" type="submit">Refund</button>
                                                </form>
                                                <form method="POST" action="{{ route('admin.hireme.invoices.rework', $invoice) }}" onsubmit="return confirm('Reopen this invoice for rework and notify both parties?');">
                                                    @csrf
                                                    <input class="input" type="text" name="reason" maxlength="500" placeholder="What must be redone?" required>
                                                    <button class="btn btn-sm" type="submit">Rework</button>
                                                </form>
                                                <a class="btn btn-sm btn-muted" href="{{ route('admin.hireme.invoices.show', $invoice) }}">Open invoice</a>
                                            </div>
                                        </details>
                                    </div>
                                @else
                                    <a class="btn btn-sm" href="{{ route('admin.hireme.invoices.show', $invoice) }}">Review</a>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="empty">No disputed invoices. Every dispute has been resolved.</td>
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
