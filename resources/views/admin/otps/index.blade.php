@extends('admin.layouts.app')

@section('title', 'OTP logs')
@section('heading', 'OTP logs')
@section('subheading', 'Verification codes are stored hashed, so plain codes are never displayed')

@section('content')
    @include('admin.otps.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Active codes</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Unused and not expired</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Verified today</span>
            <span class="stat-value">{{ number_format($stats['consumed_today']) }}</span>
            <span class="stat-hint">Codes consumed since midnight</span>
        </div>
        <div class="stat">
            <span class="stat-label">Last 24 hours</span>
            <span class="stat-value">{{ number_format($stats['last_24h']) }}</span>
            <span class="stat-hint">Codes requested</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Success rate</span>
            <span class="stat-value">{{ $stats['success_rate'] }}%</span>
            <span class="stat-hint">Consumed vs requested, all time</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">High attempts</span>
            <span class="stat-value">{{ number_format($stats['high_attempts']) }}</span>
            <span class="stat-hint">3 or more verification attempts</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Expired unused</span>
            <span class="stat-value">{{ number_format($stats['expired']) }}</span>
            <span class="stat-hint">{{ number_format($stats['distinct_phones']) }} phones in 7 days</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Codes requested per day</h2>
                <form class="filters" method="GET" action="{{ route('admin.otps.index') }}">
                    @include('admin.partials.date-filter')
                    <button class="btn btn-sm" type="submit">Apply</button>
                </form>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $series, 'label' => 'OTP requests'])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Codes by state</h2>
                <span class="badge is-gray">All time</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $stateItems])
            </div>
        </section>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Busiest phone numbers</h2>
                <a class="btn btn-sm" href="{{ route('admin.otps.phones') }}">All phones</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Phone</th>
                            <th class="num">Codes</th>
                            <th class="num">Verified</th>
                            <th class="num">Max attempts</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($topPhones as $phone)
                            <tr>
                                <td class="mono">{{ $phone->phone }}</td>
                                <td class="num">{{ number_format($phone->total) }}</td>
                                <td class="num">{{ number_format($phone->verified) }}</td>
                                <td class="num">
                                    @if ((int) $phone->max_attempts >= 3)
                                        <span class="badge is-amber">{{ $phone->max_attempts }}</span>
                                    @else
                                        {{ $phone->max_attempts }}
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="empty">No requests in this window.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Recent codes</h2>
                <a class="btn btn-sm" href="{{ route('admin.otps.codes') }}">View all</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Phone</th>
                            <th class="num">Attempts</th>
                            <th>State</th>
                            <th>Requested</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($recentOtps as $otp)
                            @php($otpState = $otp->consumed_at ? 'consumed' : ($otp->expires_at->isPast() ? 'expired' : 'active'))
                            <tr>
                                <td class="mono">{{ $otp->phone }}</td>
                                <td class="num">{{ $otp->attempts }}</td>
                                <td>
                                    @if ($otpState === 'consumed')
                                        <span class="badge is-green">Verified</span>
                                    @elseif ($otpState === 'active')
                                        <span class="badge is-blue">Active</span>
                                    @else
                                        <span class="badge is-gray">Expired</span>
                                    @endif
                                </td>
                                <td class="cell-sub">{{ $otp->created_at?->diffForHumans() }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="empty">No codes have been requested yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
@endsection
