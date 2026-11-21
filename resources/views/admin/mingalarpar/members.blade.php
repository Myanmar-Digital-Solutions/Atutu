@extends('admin.layouts.app')

@section('title', 'Mingalarpar members')
@section('heading', 'Mingalarpar')
@section('subheading', 'Cardholders, their Atutu membership and marketplace savings')

@section('content')
    @php($currency = \App\Modules\Wallet\Support\Money::label((string) config('mingalarpar.currency', 'MMK')))

    @include('admin.mingalarpar.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Members</span>
            <span class="stat-value">{{ number_format($stats['members']) }}</span>
            <span class="stat-hint">People who ever held a card</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Active cardholders</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Current cards</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Atutu memberships</span>
            <span class="stat-value">{{ number_format($stats['with_membership']) }}</span>
            <span class="stat-hint">Cardholders with a live plan</span>
        </div>
        <div class="stat">
            <span class="stat-label">Marketplace savings</span>
            <span class="stat-value">{{ number_format($stats['savings']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} approved</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.mingalarpar.members') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Card number, exact name or phone">
                <select class="select" name="membership" onchange="this.form.submit()">
                    <option value="all" @selected($membershipFilter === 'all')>Any membership</option>
                    <option value="with" @selected($membershipFilter === 'with')>With Atutu membership</option>
                    <option value="without" @selected($membershipFilter === 'without')>Card only</option>
                </select>
                <select class="select" name="card" onchange="this.form.submit()">
                    <option value="all" @selected($cardFilter === 'all')>Any card status</option>
                    <option value="active" @selected($cardFilter === 'active')>Active card</option>
                    <option value="lapsed" @selected($cardFilter === 'lapsed')>No active card</option>
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $membershipFilter !== 'all' || $cardFilter !== 'all')
                    <a class="btn btn-muted" href="{{ route('admin.mingalarpar.members') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($members->total()) }} members</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Member</th>
                        <th>Latest card</th>
                        <th>Tier</th>
                        <th>Atutu membership</th>
                        <th class="num">Visits</th>
                        <th class="num">Savings</th>
                        <th>Member since</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($members as $member)
                        @php($card = $member->mingalarparCards->first())
                        @php($currentCard = $member->mingalarparCards->first(fn ($candidate) => $candidate->isCurrent()))
                        @php($plan = $member->membershipSubscriptions->first(fn ($subscription) => $subscription->isCurrent()))
                        @php($row = $activity->get($member->id))
                        <tr>
                            <td>
                                <div class="cell-main">{{ $member->displayName() }}</div>
                                <div class="cell-sub mono">{{ $member->phone }}</div>
                            </td>
                            <td>
                                @if ($card)
                                    <div class="mono">{{ $card->card_number }}</div>
                                    <div class="cell-sub">
                                        <span class="badge {{ $currentCard ? 'is-green' : match ($card->status) {
                                            'expired' => 'is-amber',
                                            default => 'is-red',
                                        } }}">{{ $currentCard ? 'Active' : ucfirst($card->status) }}</span>
                                        {{ $card->expires_at?->format('M j, Y') ?? 'No expiry' }}
                                    </div>
                                @else
                                    <span class="cell-sub">—</span>
                                @endif
                            </td>
                            <td>
                                @if ($currentCard?->tier)
                                    <span class="badge" style="background: {{ $currentCard->tier->color }}1a; color: {{ $currentCard->tier->color }};">{{ $currentCard->tier->name }}</span>
                                @elseif ($card?->tier)
                                    <span class="cell-sub">{{ $card->tier->name }}</span>
                                @else
                                    <span class="cell-sub">—</span>
                                @endif
                            </td>
                            <td>
                                @if ($plan)
                                    <div class="cell-main">{{ $plan->plan?->name ?? 'Membership plan' }}</div>
                                    <div class="cell-sub">
                                        {{ $plan->ends_at ? $plan->ends_at->format('M j, Y') : 'No expiry' }}
                                        @if ($plan->ends_at)
                                            · {{ $plan->daysRemaining() }} days left
                                        @endif
                                    </div>
                                @else
                                    <span class="badge is-gray">No plan</span>
                                @endif
                            </td>
                            <td class="num">{{ number_format((int) ($row->visits ?? 0)) }}</td>
                            <td class="num">
                                {{ number_format((int) ($row->savings ?? 0)) }}
                                <div class="cell-sub">{{ \App\Modules\Wallet\Support\Money::label($currency) }}</div>
                            </td>
                            <td class="cell-sub">{{ $member->mingalarparCards->min('created_at')?->format('M j, Y') ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No members match these filters.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $members])
        </div>
    </section>
@endsection
