@extends('admin.layouts.app')

@section('title', 'Trade tenders')
@section('heading', 'Trade')
@section('subheading', 'G2B tenders and G2G framework agreements')

@section('content')
    @include('admin.trades.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-amber">
            <span class="stat-label">Live tenders</span>
            <span class="stat-value">{{ number_format($stats['open']) }}</span>
            <span class="stat-hint">Published, closed or evaluating</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Awarded</span>
            <span class="stat-value">{{ number_format($stats['awarded']) }}</span>
            <span class="stat-hint">All time</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Failed / cancelled</span>
            <span class="stat-value">{{ number_format($stats['failed']) }}</span>
            <span class="stat-hint">No award made</span>
        </div>
        <div class="stat">
            <span class="stat-label">Bids received</span>
            <span class="stat-value">{{ number_format($stats['bids']) }}</span>
            <span class="stat-hint">Across all tenders</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.trades.tenders') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search number, title or agency">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    @foreach (\App\Modules\Trade\Models\TradeTender::STATUSES as $option)
                        <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst(str_replace('_', ' ', $option)) }}</option>
                    @endforeach
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== 'all')
                    <a class="btn btn-muted" href="{{ route('admin.trades.tenders') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($tenders->total()) }} tenders</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Tender</th>
                        <th>Agency</th>
                        <th>Budget</th>
                        <th>Submission deadline</th>
                        <th>Opening</th>
                        <th>Lots / bids</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($tenders as $tender)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $tender->title }}</div>
                                <div class="cell-sub">{{ $tender->number }} · {{ ucfirst($tender->method) }}</div>
                            </td>
                            <td class="cell-sub">{{ $tender->agency?->name ?? '—' }}</td>
                            <td class="cell-main">
                                {{ number_format((int) $tender->budget) }}
                                <span class="cell-sub">{{ \App\Modules\Wallet\Support\Money::label($tender->currency) }}</span>
                            </td>
                            <td class="cell-sub">{{ optional($tender->submission_deadline_at)->format('M j, Y H:i') ?? '—' }}</td>
                            <td class="cell-sub">
                                {{ optional($tender->opening_at)->format('M j, Y H:i') ?? '—' }}
                                @if ($tender->opened_at)
                                    <div>Opened {{ $tender->opened_at->format('M j, Y H:i') }}</div>
                                @endif
                            </td>
                            <td class="cell-sub">{{ number_format($tender->lots_count) }} / {{ number_format($tender->bids_count) }}</td>
                            <td>
                                @php
                                    $tenderBadge = match ($tender->status) {
                                        \App\Modules\Trade\Models\TradeTender::STATUS_AWARDED => 'is-green',
                                        \App\Modules\Trade\Models\TradeTender::STATUS_PUBLISHED,
                                        \App\Modules\Trade\Models\TradeTender::STATUS_EVALUATING => 'is-amber',
                                        \App\Modules\Trade\Models\TradeTender::STATUS_CANCELLED,
                                        \App\Modules\Trade\Models\TradeTender::STATUS_FAILED => 'is-red',
                                        default => 'is-gray',
                                    };
                                @endphp
                                <span class="badge {{ $tenderBadge }}">{{ ucfirst(str_replace('_', ' ', $tender->status)) }}</span>
                                @if ($tender->awardedBid)
                                    <div class="cell-sub">{{ $tender->awardedBid->supplierOrg?->name ?? 'Supplier #'.$tender->awardedBid->supplier_org_id }}</div>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No tenders match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $tenders])
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <div>
                <strong>G2G framework agreements</strong>
                <span class="cell-sub">{{ number_format($stats['agreements']) }} active</span>
            </div>
            <span class="badge is-gray">Latest {{ $agreements->count() }}</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Agreement</th>
                        <th>Buyer agency</th>
                        <th>Seller agency</th>
                        <th>Ceiling</th>
                        <th>Consumed</th>
                        <th>Ends</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($agreements as $agreement)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $agreement->title }}</div>
                                <div class="cell-sub">{{ $agreement->number }} · v{{ $agreement->version }}</div>
                            </td>
                            <td class="cell-sub">{{ $agreement->buyerAgency?->name ?? '—' }}</td>
                            <td class="cell-sub">{{ $agreement->sellerAgency?->name ?? '—' }}</td>
                            <td class="cell-main">{{ number_format((int) $agreement->ceiling_amount) }} <span class="cell-sub">{{ \App\Modules\Wallet\Support\Money::label($agreement->currency) }}</span></td>
                            <td class="cell-sub">{{ number_format((int) $agreement->consumed_amount) }}</td>
                            <td class="cell-sub">{{ optional($agreement->ends_at)->format('M j, Y') ?? '—' }}</td>
                            <td>
                                @php
                                    $agreementBadge = match ($agreement->status) {
                                        \App\Modules\Trade\Models\TradeG2gAgreement::STATUS_ACTIVE => 'is-green',
                                        \App\Modules\Trade\Models\TradeG2gAgreement::STATUS_SUSPENDED => 'is-amber',
                                        \App\Modules\Trade\Models\TradeG2gAgreement::STATUS_TERMINATED,
                                        \App\Modules\Trade\Models\TradeG2gAgreement::STATUS_EXPIRED => 'is-red',
                                        default => 'is-gray',
                                    };
                                @endphp
                                <span class="badge {{ $agreementBadge }}">{{ ucfirst($agreement->status) }}</span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No G2G agreements yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
