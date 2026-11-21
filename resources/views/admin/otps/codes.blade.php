@extends('admin.layouts.app')

@section('title', $config['title'])
@section('heading', 'OTP logs')
@section('subheading', $config['heading'].' · '.$config['subheading'])

@section('content')
    @include('admin.otps.partials.tabs')

    <div class="stat-grid">
        @foreach ($statCards as $card)
            <div class="stat {{ $card['tone'] }}">
                <span class="stat-label">{{ $card['label'] }}</span>
                <span class="stat-value">{{ $card['display'] ?? number_format($card['value']) }}</span>
                <span class="stat-hint">{{ $card['hint'] }}</span>
            </div>
        @endforeach
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route($config['route']) }}">
                @if (in_array('search', $config['filters'], true))
                    <input class="input" type="search" name="q" value="{{ $filters['search'] }}" placeholder="Search phone number">
                @endif
                @if (in_array('state', $config['filters'], true))
                    <select class="select" name="state" onchange="this.form.submit()">
                        <option value="all" @selected($filters['state'] === 'all')>All states</option>
                        <option value="active" @selected($filters['state'] === 'active')>Active</option>
                        <option value="consumed" @selected($filters['state'] === 'consumed')>Consumed</option>
                        <option value="expired" @selected($filters['state'] === 'expired')>Expired</option>
                    </select>
                @endif
                @if (in_array('attempts', $config['filters'], true))
                    <select class="select" name="min_attempts" onchange="this.form.submit()">
                        <option value="0" @selected($filters['min_attempts'] === 0)>Any attempts</option>
                        <option value="1" @selected($filters['min_attempts'] === 1)>1+ attempts</option>
                        <option value="3" @selected($filters['min_attempts'] === 3)>3+ attempts</option>
                        <option value="5" @selected($filters['min_attempts'] === 5)>5+ attempts</option>
                    </select>
                @endif
                @if (in_array('sort', $config['filters'], true))
                    <select class="select" name="sort" onchange="this.form.submit()">
                        <option value="newest" @selected($filters['sort'] === 'newest')>Newest first</option>
                        <option value="oldest" @selected($filters['sort'] === 'oldest')>Oldest first</option>
                        <option value="attempts" @selected($filters['sort'] === 'attempts')>Most attempts</option>
                    </select>
                @endif
                @if (in_array('dates', $config['filters'], true))
                    @include('admin.partials.date-filter')
                @endif
                <button class="btn" type="submit">Filter</button>
                @if ($filters['search'] !== '' || request('state') || request('min_attempts') || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route($config['route']) }}">Reset</a>
                @endif
                <a class="btn btn-muted" href="{{ route('admin.otps.export', $exportQuery) }}">Export CSV</a>
            </form>
            <span class="badge is-gray">{{ number_format($otps->total()) }} codes</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Phone</th>
                        <th class="num">Attempts</th>
                        <th>State</th>
                        <th>Requested</th>
                        <th>Expires</th>
                        <th>Consumed</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($otps as $otp)
                        @php($otpState = $otp->consumed_at ? 'consumed' : ($otp->expires_at->isPast() ? 'expired' : 'active'))
                        <tr>
                            <td class="mono">{{ $otp->id }}</td>
                            <td class="mono">{{ $otp->phone }}</td>
                            <td class="num">
                                @if ($otp->attempts >= 3)
                                    <span class="badge is-amber">{{ $otp->attempts }}</span>
                                @else
                                    {{ $otp->attempts }}
                                @endif
                            </td>
                            <td>
                                @if ($otpState === 'consumed')
                                    <span class="badge is-green">Verified</span>
                                @elseif ($otpState === 'active')
                                    <span class="badge is-blue">Active</span>
                                @else
                                    <span class="badge is-gray">Expired</span>
                                @endif
                            </td>
                            <td class="cell-sub">{{ $otp->created_at?->format('M j, Y H:i:s') }}</td>
                            <td class="cell-sub">{{ $otp->expires_at?->format('M j, Y H:i:s') }}</td>
                            <td class="cell-sub">{{ $otp->consumed_at?->format('M j, Y H:i:s') ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">{{ $config['empty'] }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $otps])
        </div>
    </section>
@endsection
