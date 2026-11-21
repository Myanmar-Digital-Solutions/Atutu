@extends('admin.layouts.app')

@section('title', 'HireMe offers')
@section('heading', 'HireMe')
@section('subheading', 'Every price proposal, counter-offer and expiry clock')

@section('content')
    @include('admin.hireme.partials.tabs', ['stats' => $stats])

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Total offers</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All time</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Pending</span>
            <span class="stat-value">{{ number_format($stats['pending']) }}</span>
            <span class="stat-hint">Still actionable</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Expiring soon</span>
            <span class="stat-value">{{ number_format($stats['expiring']) }}</span>
            <span class="stat-hint">Within 2 hours</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Accepted</span>
            <span class="stat-value">{{ number_format($stats['accepted']) }}</span>
            <span class="stat-hint">Converted to jobs</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Expired</span>
            <span class="stat-value">{{ number_format($stats['expired']) }}</span>
            <span class="stat-hint">Never answered</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Accepted value</span>
            <span class="stat-value">{{ number_format($stats['value']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.hire_me.currency', 'MMK')) }} contracted</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Offer history</h2>
            <div style="display:flex;gap:8px;">
                <a class="btn btn-sm" href="{{ route('admin.hireme.requests.index') }}">Requests</a>
                <a class="btn btn-sm" href="{{ route('admin.hireme.offers.export', request()->query()) }}">Export CSV</a>
            </div>
        </div>
        <form class="filters" method="GET" action="{{ route('admin.hireme.offers.index') }}">
            <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Request code, title or professional">
            <select class="select" name="status" onchange="this.form.submit()">
                <option value="">All statuses</option>
                @foreach (\App\Modules\HireMe\Models\HireOffer::STATUSES as $option)
                    <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
                @endforeach
            </select>
            <select class="select" name="profession" onchange="this.form.submit()">
                <option value="">All professions</option>
                @foreach ($professions as $option)
                    <option value="{{ $option->code }}" @selected($profession === $option->code)>{{ $option->name_en }}</option>
                @endforeach
            </select>
            <label class="check" style="margin:0;">
                <input type="checkbox" name="expiring" value="1" @checked($expiring) onchange="this.form.submit()">
                Expiring soon
            </label>
            <input class="input" type="date" name="from" value="{{ request('from') }}" aria-label="From date">
            <input class="input" type="date" name="to" value="{{ request('to') }}" aria-label="To date">
            <button class="btn" type="submit">Filter</button>
            <a class="btn btn-muted" href="{{ route('admin.hireme.offers.index') }}">Reset</a>
        </form>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Offer</th>
                        <th>Request</th>
                        <th>Professional</th>
                        <th>Offered by</th>
                        <th class="num">Total</th>
                        <th class="num">Sessions</th>
                        <th>Plan</th>
                        <th>Status</th>
                        <th>Expires</th>
                        <th>Created</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($offers as $offer)
                        @php
                            $offerBadge = match ($offer->status) {
                                \App\Modules\HireMe\Models\HireOffer::STATUS_ACCEPTED => 'is-green',
                                \App\Modules\HireMe\Models\HireOffer::STATUS_PENDING => $offer->isExpired() ? 'is-red' : 'is-amber',
                                \App\Modules\HireMe\Models\HireOffer::STATUS_REJECTED,
                                \App\Modules\HireMe\Models\HireOffer::STATUS_WITHDRAWN => 'is-gray',
                                default => 'is-red',
                            };
                        @endphp
                        <tr>
                            <td>
                                <a class="mono" href="{{ route('admin.hireme.offers.show', $offer) }}">Offer #{{ $offer->id }}</a>
                                <div class="cell-sub">{{ $offer->job_type ? ucfirst(str_replace('_', ' ', $offer->job_type)) : '—' }}</div>
                            </td>
                            <td>
                                @if ($offer->request)
                                    <a class="mono" href="{{ route('admin.hireme.requests.show', $offer->request) }}">{{ $offer->request->code }}</a>
                                    <div class="cell-sub">{{ $offer->request->title }}</div>
                                @else
                                    <span class="cell-sub">Deleted request</span>
                                @endif
                            </td>
                            <td>
                                @if ($offer->professional)
                                    <div class="cell-main">{{ $offer->professional->displayName() }}</div>
                                    <div class="cell-sub">{{ $offer->profile?->profession ? ucfirst(str_replace('_', ' ', $offer->profile->profession)) : 'No profile' }}</div>
                                @else
                                    <span class="cell-sub">—</span>
                                @endif
                            </td>
                            <td><span class="badge is-gray">{{ ucfirst($offer->offered_by) }}</span></td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format($offer->total_amount, $offer->currency) }}</td>
                            <td class="num">{{ $offer->sessions_count ?: ($offer->sessions->count() ?: '—') }}</td>
                            <td class="cell-sub">{{ $offer->settlement_plan ? ucfirst(str_replace('_', ' ', $offer->settlement_plan)) : '—' }}</td>
                            <td>
                                <span class="badge {{ $offerBadge }}">{{ ucfirst($offer->status) }}</span>
                                @if ($offer->isPending() && $offer->isExpired())
                                    <div class="cell-sub">Past expiry</div>
                                @endif
                            </td>
                            <td class="cell-sub">{{ $offer->expires_at?->format('M j, Y H:i') ?? 'No expiry' }}</td>
                            <td class="cell-sub">{{ $offer->created_at?->format('M j, Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="10" class="empty">No offers match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $offers])
        </div>
    </section>
@endsection
