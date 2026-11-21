@extends('admin.layouts.app')

@section('title', 'OTP phones')
@section('heading', 'OTP logs')
@section('subheading', 'Verification activity grouped by phone number')

@section('content')
    @include('admin.otps.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-violet">
            <span class="stat-label">Phone numbers</span>
            <span class="stat-value">{{ number_format($summary['distinct_phones']) }}</span>
            <span class="stat-hint">Requested codes in this window</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Codes requested</span>
            <span class="stat-value">{{ number_format($summary['total']) }}</span>
            <span class="stat-hint">Across all phones</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Verified</span>
            <span class="stat-value">{{ number_format($summary['consumed']) }}</span>
            <span class="stat-hint">{{ $summary['success_rate'] }}% success rate</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">High attempts</span>
            <span class="stat-value">{{ number_format($summary['high_attempts']) }}</span>
            <span class="stat-hint">Codes with 3+ attempts</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.otps.phones') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search phone number">
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.otps.phones') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($phones->total()) }} phones</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Phone</th>
                        <th class="num">Requests</th>
                        <th class="num">Verified</th>
                        <th class="num">Expired unused</th>
                        <th class="num">Max attempts</th>
                        <th>Last request</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($phones as $phone)
                        <tr>
                            <td class="mono">{{ $phone->phone }}</td>
                            <td class="num">{{ number_format($phone->total) }}</td>
                            <td class="num">{{ number_format($phone->verified) }}</td>
                            <td class="num">{{ number_format($phone->expired) }}</td>
                            <td class="num">
                                @if ((int) $phone->max_attempts >= 3)
                                    <span class="badge is-amber">{{ $phone->max_attempts }}</span>
                                @else
                                    {{ $phone->max_attempts }}
                                @endif
                            </td>
                            <td class="cell-sub">
                                {{ $phone->last_requested_at ? \Illuminate\Support\Carbon::parse($phone->last_requested_at)->format('M j, Y H:i') : '—' }}
                            </td>
                            <td>
                                <a class="btn btn-sm" href="{{ route('admin.otps.codes', ['q' => $phone->phone]) }}">Codes</a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No phone activity matches this search.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $phones])
        </div>
    </section>
@endsection
