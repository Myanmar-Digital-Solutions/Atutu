@extends('admin.layouts.app')

@section('title', 'Advertise · '.$ad->headline)
@section('heading', 'Advertise')
@section('subheading', $ad->headline.' · Campaign creative, targeting and delivery')

@section('content')
    @php($currency = config('atutu.wallet.currency', 'ATT'))

    @include('admin.ads.partials.tabs')

    @php($badge = match ($ad->status) {
        'active' => 'is-green',
        'pending' => 'is-amber',
        'paused' => 'is-violet',
        'completed' => 'is-blue',
        'rejected' => 'is-red',
        default => 'is-gray',
    })

    <div class="stat-grid">
        <div class="stat is-amber">
            <span class="stat-label">Budget</span>
            <span class="stat-value">{{ number_format($stats['budget']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} prepaid from wallet</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Spent</span>
            <span class="stat-value">{{ number_format($stats['spent']) }}</span>
            <span class="stat-hint">Billed from impressions</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Remaining</span>
            <span class="stat-value">{{ number_format($stats['remaining']) }}</span>
            <span class="stat-hint">Refundable on cancel</span>
        </div>
        <div class="stat">
            <span class="stat-label">Impressions</span>
            <span class="stat-value">{{ number_format($stats['impressions']) }}</span>
            <span class="stat-hint">Served to targeted viewers</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Reach</span>
            <span class="stat-value">{{ number_format($stats['reach']) }}</span>
            <span class="stat-hint">Unique viewers</span>
        </div>
        <div class="stat">
            <span class="stat-label">Clicks</span>
            <span class="stat-value">{{ number_format($stats['clicks']) }}</span>
            <span class="stat-hint">{{ number_format($stats['ctr'], 2) }}% click-through</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Creative</h2>
                <span class="badge {{ $badge }}">
                    {{ $ad->status === 'pending' ? 'Awaiting review' : ucfirst($ad->status) }}
                </span>
            </div>
            <div class="panel-body">
                @if ($ad->imageUrl())
                    <img src="{{ $ad->imageUrl() }}" alt="{{ $ad->headline }}" style="max-width: 100%; border-radius: 10px; margin-bottom: 16px;">
                @endif
                <div class="cell-main" style="font-size: 18px;">{{ $ad->headline }}</div>
                @if ($ad->tagline)
                    <div class="cell-sub">{{ $ad->tagline }}</div>
                @endif
                <div style="margin-top: 12px;">
                    <a class="btn btn-sm" href="{{ $ad->link_url }}" target="_blank" rel="noopener noreferrer">{{ $ad->link_url }}</a>
                </div>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Targeting & billing</h2>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <tbody>
                        <tr>
                            <th>Advertiser</th>
                            <td>
                                @if ($ad->user)
                                    <a href="{{ route('admin.users.show', $ad->user) }}">{{ $ad->user->displayName() }}</a>
                                    <div class="cell-sub mono">#{{ $ad->user_id }}</div>
                                @else
                                    Deleted member <span class="cell-sub mono">#{{ $ad->user_id }}</span>
                                @endif
                            </td>
                        </tr>
                        <tr>
                            <th>Placement</th>
                            <td>{{ \Illuminate\Support\Str::headline($ad->slot) }} <span class="cell-sub mono">{{ $ad->size }}</span></td>
                        </tr>
                        <tr>
                            <th>Audience</th>
                            <td>{{ \Illuminate\Support\Str::headline($ad->target_audience) }}</td>
                        </tr>
                        <tr>
                            <th>Location</th>
                            <td>{{ $ad->target_location ?: 'All locations' }}</td>
                        </tr>
                        <tr>
                            <th>Rate</th>
                            <td>{{ \App\Modules\Wallet\Support\Money::format($ad->cpm, $currency) }} / 1,000 impressions</td>
                        </tr>
                        <tr>
                            <th>Purchased length</th>
                            <td>{{ (int) $ad->duration_days }} day(s)</td>
                        </tr>
                        <tr>
                            <th>Schedule</th>
                            <td>
                                {{ $ad->starts_at?->format('M j, Y H:i') ?? '—' }}
                                → {{ $ad->ends_at?->format('M j, Y H:i') ?? '—' }}
                            </td>
                        </tr>
                        @if ($ad->paused_at)
                            <tr>
                                <th>Paused at</th>
                                <td>{{ $ad->paused_at->format('M j, Y H:i') }}</td>
                            </tr>
                        @endif
                        @if ($ad->reviewed_at)
                            <tr>
                                <th>Reviewed</th>
                                <td>
                                    {{ $ad->reviewed_at->format('M j, Y H:i') }}
                                    @if ($ad->reviewer)
                                        <span class="cell-sub">by {{ $ad->reviewer->displayName() }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endif
                        @if ($ad->review_note)
                            <tr>
                                <th>Review note</th>
                                <td>{{ $ad->review_note }}</td>
                            </tr>
                        @endif
                        <tr>
                            <th>Created</th>
                            <td>{{ $ad->created_at?->format('M j, Y H:i') ?? '—' }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            @if (in_array($ad->status, [
                \App\Modules\Ads\Models\AdCampaign::STATUS_PENDING,
                \App\Modules\Ads\Models\AdCampaign::STATUS_ACTIVE,
                \App\Modules\Ads\Models\AdCampaign::STATUS_PAUSED,
            ], true))
                <div class="panel-foot" style="display: flex; gap: 8px; flex-wrap: wrap;">
                    @if ($ad->status === \App\Modules\Ads\Models\AdCampaign::STATUS_PENDING)
                        <form method="POST" action="{{ route('admin.ads.approve', $ad) }}" onsubmit="return confirm('Approve this campaign and start delivery?');">
                            @csrf
                            <button class="btn btn-success" type="submit">Approve &amp; start</button>
                        </form>
                        <details style="flex-basis: 100%;">
                            <summary class="cell-sub" style="cursor: pointer;">Reject…</summary>
                            <form method="POST" action="{{ route('admin.ads.reject', $ad) }}" style="display: flex; gap: 6px; margin-top: 6px;">
                                @csrf
                                <input class="input" type="text" name="reason" maxlength="255" required placeholder="Reason shown to the advertiser">
                                <button class="btn btn-danger" type="submit">Reject &amp; refund</button>
                            </form>
                        </details>
                    @elseif ($ad->status === \App\Modules\Ads\Models\AdCampaign::STATUS_ACTIVE)
                        <form method="POST" action="{{ route('admin.ads.pause', $ad) }}">
                            @csrf
                            <button class="btn btn-muted" type="submit">Pause delivery</button>
                        </form>
                    @elseif ($ad->status === \App\Modules\Ads\Models\AdCampaign::STATUS_PAUSED)
                        <form method="POST" action="{{ route('admin.ads.resume', $ad) }}">
                            @csrf
                            <button class="btn btn-success" type="submit">Resume delivery</button>
                        </form>
                    @endif
                    <form method="POST" action="{{ route('admin.ads.cancel', $ad) }}" onsubmit="return confirm('Cancel this campaign and refund the unspent budget to the advertiser?');">
                        @csrf
                        <button class="btn btn-danger" type="submit">Cancel campaign &amp; refund</button>
                    </form>
                </div>
            @endif
        </section>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Impressions per day</h2>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $series, 'label' => 'Impressions'])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Clicks per day</h2>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $clicksSeries, 'label' => 'Clicks'])
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Spend per day</h2>
            <span class="badge is-gray">{{ \App\Modules\Wallet\Support\Money::label($currency) }}</span>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $spendSeries, 'label' => 'Spend'])
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.ads.show', $ad) }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search viewer name or member id">
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '')
                    <a class="btn btn-muted" href="{{ route('admin.ads.show', $ad) }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($viewers->total()) }} viewers</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Viewer</th>
                        <th>First seen</th>
                        <th>Clicked</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($viewers as $viewer)
                        <tr>
                            <td>
                                @if ($viewer->user)
                                    <div class="cell-main">
                                        <a href="{{ route('admin.users.show', $viewer->user) }}">{{ $viewer->user->displayName() }}</a>
                                    </div>
                                    <div class="cell-sub mono">#{{ $viewer->user_id }}</div>
                                @else
                                    <div class="cell-main">Deleted member</div>
                                    <div class="cell-sub mono">#{{ $viewer->user_id }}</div>
                                @endif
                            </td>
                            <td class="cell-sub">{{ $viewer->first_seen_at?->format('M j, Y H:i') ?? '—' }}</td>
                            <td>
                                @if ($viewer->clicked_at)
                                    <span class="badge is-green">Yes</span>
                                    <span class="cell-sub">{{ $viewer->clicked_at->format('M j, Y H:i') }}</span>
                                @else
                                    <span class="badge is-gray">No</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="3" class="empty">This campaign has not been served yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $viewers])
        </div>
    </section>
@endsection
