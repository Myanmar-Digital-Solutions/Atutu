@extends('admin.layouts.app')

@section('title', 'Donations')
@section('heading', 'Donations')
@section('subheading', 'Every receipt, refund and campaign allocation')

@section('content')
    @php($currency = config('atutu.donations.currency', 'MMK'))

    @include('admin.donations.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Receipts</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All donations on record</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Raised</span>
            <span class="stat-value">{{ number_format($stats['raised']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} completed</span>
        </div>
        <div class="stat">
            <span class="stat-label">Average gift</span>
            <span class="stat-value">{{ number_format($stats['average']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} per completed donation</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Refunded</span>
            <span class="stat-value">{{ number_format($stats['refunded']) }}</span>
            <span class="stat-hint">{{ number_format($stats['refunded_count']) }} reversed receipts</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.donations.records') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Receipt, donor name or phone">
                <select class="select" name="campaign_id" onchange="this.form.submit()">
                    <option value="0">All campaigns</option>
                    @foreach ($campaignOptions as $option)
                        <option value="{{ $option->id }}" @selected($campaignId === $option->id)>{{ $option->title }}</option>
                    @endforeach
                </select>
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    @foreach (\App\Modules\Donations\Models\Donation::STATUSES as $option)
                        <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== 'all' || $campaignId > 0)
                    <a class="btn btn-muted" href="{{ route('admin.donations.records') }}">Reset</a>
                @endif
            </form>
            <a class="btn btn-sm" href="{{ route('admin.donations.export', request()->query()) }}">Export CSV</a>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Receipt</th>
                        <th>Donor</th>
                        <th>Campaign</th>
                        <th class="num">Amount</th>
                        <th>Message</th>
                        <th>Status</th>
                        <th>Received</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($donations as $donation)
                        <tr data-record="{{ route('admin.records.show', ['donation', $donation->id]) }}">
                            <td>
                                <div class="mono">{{ $donation->reference ?? '#'.$donation->id }}</div>
                                @if ($donation->recurring_plan_id)
                                    <div class="cell-sub">Recurring #{{ $donation->recurring_plan_id }}</div>
                                @endif
                            </td>
                            <td>
                                <div class="cell-main">{{ $donation->anonymous ? 'Anonymous' : ($donation->user?->displayName() ?? 'Deleted member') }}</div>
                                <div class="cell-sub mono">{{ $donation->user?->phone }}</div>
                            </td>
                            <td>
                                @if ($donation->campaign)
                                    <a href="{{ route('admin.donations.show', $donation->campaign) }}">{{ $donation->campaign->title }}</a>
                                @else
                                    <span class="cell-sub">Deleted campaign</span>
                                @endif
                            </td>
                            <td class="num">
                                {{ number_format((int) $donation->amount) }}
                                <div class="cell-sub">{{ \App\Modules\Wallet\Support\Money::label($donation->currency) }}</div>
                            </td>
                            <td class="cell-sub">{{ $donation->message ? \Illuminate\Support\Str::limit($donation->message, 60) : '—' }}</td>
                            <td>
                                <span class="badge {{ $donation->isRefunded() ? 'is-red' : 'is-green' }}">
                                    {{ ucfirst($donation->status) }}
                                </span>
                                @if ($donation->isRefunded())
                                    <div class="cell-sub">{{ $donation->refunded_at?->format('M j, Y') }}</div>
                                @endif
                            </td>
                            <td class="cell-sub">{{ $donation->created_at?->format('M j, Y H:i') }}</td>
                            <td>
                                @if (! $donation->isRefunded())
                                    <form method="POST" action="{{ route('admin.donations.refund', $donation) }}" style="display:flex;gap:6px;">
                                        @csrf
                                        <input class="input" type="text" name="reason" placeholder="Reason" maxlength="255" style="width:130px;">
                                        <button class="btn btn-sm btn-muted" type="submit">Refund</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No donations match these filters.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $donations])
        </div>
    </section>
@endsection
