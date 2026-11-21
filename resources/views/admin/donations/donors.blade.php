@extends('admin.layouts.app')

@section('title', 'Donation donors')
@section('heading', 'Donations')
@section('subheading', 'Supporters ranked by lifetime giving')

@section('content')
    @php($currency = config('atutu.donations.currency', 'MMK'))

    @include('admin.donations.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Donors</span>
            <span class="stat-value">{{ number_format($stats['donors']) }}</span>
            <span class="stat-hint">Unique supporters</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Raised</span>
            <span class="stat-value">{{ number_format($stats['raised']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} completed</span>
        </div>
        <div class="stat">
            <span class="stat-label">Average lifetime</span>
            <span class="stat-value">{{ number_format($stats['average']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} per donor</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Repeat donors</span>
            <span class="stat-value">{{ number_format($stats['repeat']) }}</span>
            <span class="stat-hint">Gave more than once</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.donations.donors') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Donor name or phone">
                <button class="btn" type="submit">Search</button>
                @if ($search !== '')
                    <a class="btn btn-muted" href="{{ route('admin.donations.donors') }}">Reset</a>
                @endif
            </form>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Donor</th>
                        <th class="num">Donations</th>
                        <th class="num">Total given</th>
                        <th class="num">Average</th>
                        <th>First gift</th>
                        <th>Last gift</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($donors as $donor)
                        @php($total = (int) $donor->total_amount)
                        @php($count = (int) $donor->donations_count)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $donor->user?->displayName() ?? 'Deleted member' }}</div>
                                <div class="cell-sub mono">{{ $donor->user?->phone }}</div>
                            </td>
                            <td class="num">
                                {{ number_format($count) }}
                                @if ($count > 1)
                                    <div class="cell-sub">Repeat donor</div>
                                @endif
                            </td>
                            <td class="num"><strong>{{ number_format($total) }}</strong> <span class="cell-sub">{{ \App\Modules\Wallet\Support\Money::label($currency) }}</span></td>
                            <td class="num">{{ number_format($count > 0 ? (int) round($total / $count) : 0) }}</td>
                            <td class="cell-sub">{{ $donor->first_donation_at ? \Illuminate\Support\Carbon::parse($donor->first_donation_at)->format('M j, Y') : '—' }}</td>
                            <td class="cell-sub">{{ $donor->last_donation_at ? \Illuminate\Support\Carbon::parse($donor->last_donation_at)->format('M j, Y') : '—' }}</td>
                            <td>
                                @if ($donor->user)
                                    <a class="btn btn-sm" href="{{ route('admin.users.show', $donor->user_id) }}">Profile</a>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No donors match these filters.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $donors])
        </div>
    </section>
@endsection
