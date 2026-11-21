@extends('admin.layouts.app')

@section('title', 'Advertise · Review queue')
@section('heading', 'Advertise')
@section('subheading', 'Campaigns waiting for creative approval before delivery starts')

@section('content')
    @php($currency = config('atutu.wallet.currency', 'ATT'))

    @include('admin.ads.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-amber">
            <span class="stat-label">Awaiting review</span>
            <span class="stat-value">{{ number_format($stats['pending']) }}</span>
            <span class="stat-hint">Oldest creatives first</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Budget reserved</span>
            <span class="stat-value">{{ number_format($stats['reserved']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} held from wallets</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Approved today</span>
            <span class="stat-value">{{ number_format($stats['approved_today']) }}</span>
            <span class="stat-hint">Creatives that went live</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Rejected today</span>
            <span class="stat-value">{{ number_format($stats['rejected_today']) }}</span>
            <span class="stat-hint">Budget refunded to advertisers</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.ads.pending') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search campaign or advertiser">
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '')
                    <a class="btn btn-muted" href="{{ route('admin.ads.pending') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($campaigns->total()) }} in queue</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Creative</th>
                        <th>Advertiser</th>
                        <th>Placement</th>
                        <th>Targeting</th>
                        <th class="num">Budget</th>
                        <th>Submitted</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($campaigns as $campaign)
                        <tr>
                            <td>
                                <div style="display:flex;gap:10px;align-items:flex-start;">
                                    @if ($campaign->imageUrl())
                                        <img src="{{ $campaign->imageUrl() }}" alt="" style="width:48px;height:48px;object-fit:cover;border-radius:8px;flex-shrink:0;">
                                    @endif
                                    <div>
                                        <div class="cell-main">
                                            <a href="{{ route('admin.ads.show', $campaign) }}">{{ $campaign->headline }}</a>
                                        </div>
                                        @if ($campaign->tagline)
                                            <div class="cell-sub">{{ $campaign->tagline }}</div>
                                        @endif
                                        <div class="cell-sub mono">#{{ $campaign->id }}</div>
                                    </div>
                                </div>
                            </td>
                            <td>
                                @if ($campaign->user)
                                    <a href="{{ route('admin.users.show', $campaign->user) }}">{{ $campaign->user->displayName() }}</a>
                                    <div class="cell-sub mono">#{{ $campaign->user_id }}</div>
                                @else
                                    Deleted member <span class="cell-sub mono">#{{ $campaign->user_id }}</span>
                                @endif
                            </td>
                            <td class="cell-sub">
                                {{ \Illuminate\Support\Str::headline($campaign->slot) }}
                                <div class="mono">{{ $campaign->size }}</div>
                            </td>
                            <td class="cell-sub">
                                {{ \Illuminate\Support\Str::headline($campaign->target_audience) }}
                                <div>{{ $campaign->target_location ?: 'All locations' }}</div>
                            </td>
                            <td class="num">
                                {{ number_format($campaign->budget) }}
                                <div class="cell-sub">{{ \App\Modules\Wallet\Support\Money::format($campaign->cpm, $currency) }} / 1k</div>
                            </td>
                            <td class="cell-sub">
                                {{ $campaign->created_at?->format('M j, Y H:i') }}
                                <div>{{ $campaign->created_at?->diffForHumans() }}</div>
                            </td>
                            <td>
                                <div style="display:flex;flex-direction:column;gap:6px;">
                                    <form method="POST" action="{{ route('admin.ads.approve', $campaign) }}" onsubmit="return confirm('Approve this campaign and start delivery?');">
                                        @csrf
                                        <button class="btn btn-success btn-sm" type="submit">Approve</button>
                                    </form>
                                    <details>
                                        <summary class="cell-sub" style="cursor:pointer;">Reject…</summary>
                                        <form method="POST" action="{{ route('admin.ads.reject', $campaign) }}" style="display:flex;gap:6px;margin-top:6px;">
                                            @csrf
                                            <input class="input" type="text" name="reason" maxlength="255" required placeholder="Reason">
                                            <button class="btn btn-danger btn-sm" type="submit">Reject</button>
                                        </form>
                                    </details>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">Nothing is waiting for review.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $campaigns])
        </div>
    </section>
@endsection
