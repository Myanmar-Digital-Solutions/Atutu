@extends('admin.layouts.app')

@section('title', 'Income profile')
@section('heading', 'Income universe')
@section('subheading', 'A member\'s earnings across every stream and their public profile')

@section('content')
    @php($totals = $summary['totals'])

    <section class="panel">
        <div class="panel-head">
            <div>
                <div class="cell-main" style="font-size:1.15rem;">
                    {{ $member->displayName() }}
                    @if ($profile->is_public)
                        <span class="badge is-green">Public profile</span>
                    @else
                        <span class="badge is-gray">Private profile</span>
                    @endif
                    <span class="badge is-gray">{{ $totals['tier']['label'] }}</span>
                    @if ($profile->show_amounts)
                        <span class="badge is-blue">Amounts shown</span>
                    @else
                        <span class="badge is-gray">Amounts hidden</span>
                    @endif
                </div>
                <div class="cell-sub">
                    <a href="{{ route('admin.users.show', $member->id) }}">{{ $member->phone }}</a>
                    @if ($member->username)
                        · &#64;{{ $member->username }}
                    @endif
                    · Joined {{ $member->created_at?->format('M j, Y') }}
                </div>
                <div class="cell-sub">{{ $profile->headline ?: 'No headline yet' }}</div>
            </div>
            <div class="profile-actions">
                <a class="btn btn-sm" href="{{ route('admin.economy.index') }}">Back to profiles</a>
                <form method="POST" action="{{ route('admin.economy.profiles.visibility', $profile) }}">
                    @csrf
                    <input type="hidden" name="is_public" value="{{ $profile->is_public ? '0' : '1' }}">
                    <button class="btn btn-sm btn-primary" type="submit">{{ $profile->is_public ? 'Make private' : 'Publish profile' }}</button>
                </form>
                <form method="POST" action="{{ route('admin.economy.profiles.amounts', $profile) }}">
                    @csrf
                    <input type="hidden" name="show_amounts" value="{{ $profile->show_amounts ? '0' : '1' }}">
                    <button class="btn btn-sm" type="submit">{{ $profile->show_amounts ? 'Hide amounts' : 'Show amounts' }}</button>
                </form>
            </div>
        </div>

        <div class="stat-grid">
            <div class="stat">
                <span class="stat-label">Lifetime income</span>
                <span class="stat-value">{{ number_format($totals['lifetime']) }}</span>
                <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($summary['currency']) }} · {{ number_format($totals['payouts']) }} payouts</span>
            </div>
            <div class="stat is-green">
                <span class="stat-label">This month</span>
                <span class="stat-value">{{ number_format($totals['this_month']) }}</span>
                <span class="stat-hint">{{ number_format($totals['last_30_days']) }} in last 30 days</span>
            </div>
            <div class="stat is-violet">
                <span class="stat-label">Tier</span>
                <span class="stat-value">{{ $totals['tier']['label'] }}</span>
                <span class="stat-hint">
                    @if ($totals['tier']['next'])
                        {{ number_format($totals['tier']['next_remaining']) }} to {{ $totals['tier']['next']['label'] }}
                    @else
                        Top tier reached
                    @endif
                </span>
            </div>
            <div class="stat is-gray">
                <span class="stat-label">Platform rank</span>
                <span class="stat-value">{{ $rank ? '#'.number_format($rank['rank']) : '—' }}</span>
                <span class="stat-hint">
                    @if ($rank)
                        of {{ number_format($rank['earners']) }} earners all time · {{ number_format($rank['amount']) }}
                    @else
                        No income recorded yet
                    @endif
                </span>
            </div>
        </div>

        @if ($totals['monthly_goal'])
            <div class="panel-body">
                <p class="help">
                    Monthly goal {{ \App\Modules\Wallet\Support\Money::format($totals['monthly_goal'], $profile->currency) }} ·
                    {{ number_format(((int) $totals['goal_progress_bps']) / 100, 1) }}% reached this month
                </p>
                <div class="bar-track">
                    <div class="bar-fill is-green" style="width: {{ max(0, min(100, (int) round($totals['goal_progress_bps'] / 100))) }}%"></div>
                </div>
            </div>
        @endif
    </section>

    <div class="two-col">
        <section class="panel">
            <div class="panel-head">
                <strong>Income streams</strong>
                <span class="help">Lifetime net of reversals</span>
            </div>
            @if ($summary['categories'] === [])
                <div class="panel-body"><p class="help">No income recorded for this member yet.</p></div>
            @else
                <div class="bar-list">
                    @foreach ($summary['categories'] as $category)
                        <div class="bar-row">
                            <span class="bar-label">{{ $category['label'] }}</span>
                            <span class="bar-track">
                                <span class="bar-fill" style="width: {{ max(2, (int) round($category['share_bps'] / 100)) }}%"></span>
                            </span>
                            <span class="bar-value">{{ number_format($category['amount']) }} <span class="cell-sub">({{ number_format($category['count']) }})</span></span>
                        </div>
                    @endforeach
                </div>
            @endif
        </section>

        <section class="panel">
            <div class="panel-head">
                <strong>Recent income</strong>
                <span class="help">Latest settled payouts</span>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Stream</th>
                            <th>Source</th>
                            <th>Amount</th>
                            <th>Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($summary['recent'] as $entry)
                            <tr>
                                <td><span class="badge is-blue tiny">{{ $entry['category_label'] ?? 'Other' }}</span></td>
                                <td>
                                    <div class="cell-main">{{ $entry['label'] }}</div>
                                    <div class="cell-sub">{{ $entry['description'] }}</div>
                                </td>
                                <td class="num">{{ number_format($entry['amount']) }} <span class="cell-sub">{{ \App\Modules\Wallet\Support\Money::label($entry['currency']) }}</span></td>
                                <td class="num">{{ $entry['created_at'] ? \Illuminate\Support\Carbon::parse($entry['created_at'])->format('M j, Y') : '—' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4"><p class="help">No settled income yet.</p></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <strong>Last six months</strong>
            <span class="help">Net income per month</span>
        </div>
        <div class="bar-list">
            @php($peak = max(1, max(array_column($summary['monthly'], 'amount'))))
            @foreach ($summary['monthly'] as $month)
                <div class="bar-row">
                    <span class="bar-label">{{ $month['label'] }}</span>
                    <span class="bar-track">
                        <span class="bar-fill is-green" style="width: {{ max(1, (int) round(($month['amount'] / $peak) * 100)) }}%"></span>
                    </span>
                    <span class="bar-value">{{ number_format($month['amount']) }}</span>
                </div>
            @endforeach
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <strong>Public profile</strong>
            <span class="help">What the leaderboard shows</span>
        </div>
        <div class="panel-body">
            <p><strong>Selected streams:</strong>
                @php($selected = collect($profile->categories ?? [])->filter(fn ($key) => $catalog->has($key)))
                @if ($selected->isEmpty())
                    <span class="badge is-gray tiny">None</span>
                @else
                    @foreach ($selected as $key)
                        <span class="badge is-blue tiny">{{ $catalog[$key]['label'] }}</span>
                    @endforeach
                @endif
            </p>
            <p class="help">
                {{ $profile->is_public ? 'Listed on the public high-earner leaderboard.' : 'Not listed publicly.' }}
                {{ $profile->show_amounts ? 'Earnings are shown to other members.' : 'Earnings are hidden; only rank and tier are shown.' }}
                Updated {{ $profile->updated_at?->diffForHumans() ?? 'never' }}.
            </p>
        </div>
    </section>
@endsection
