@extends('admin.layouts.app')

@section('title', 'Mini apps promotions')
@section('heading', 'Mini apps')
@section('subheading', 'Discounts and offers surfaced across the business directory')

@section('content')
    @include('admin.miniapps.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Promotions</span>
            <span class="stat-value">{{ number_format($counts['total']) }}</span>
            <span class="stat-hint">All time</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Active</span>
            <span class="stat-value">{{ number_format($counts['active']) }}</span>
            <span class="stat-hint">Running now</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Scheduled</span>
            <span class="stat-value">{{ number_format($counts['scheduled']) }}</span>
            <span class="stat-hint">Starting later</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Expired</span>
            <span class="stat-value">{{ number_format($counts['expired']) }}</span>
            <span class="stat-hint">Past the end date</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Paused</span>
            <span class="stat-value">{{ number_format($counts['inactive']) }}</span>
            <span class="stat-hint">Switched off</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.miniapps.promotions') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search title, code or business">
                <select class="select" name="state" onchange="this.form.submit()">
                    <option value="all" @selected($state === 'all')>All promotions</option>
                    <option value="active" @selected($state === 'active')>Active</option>
                    <option value="scheduled" @selected($state === 'scheduled')>Scheduled</option>
                    <option value="expired" @selected($state === 'expired')>Expired</option>
                    <option value="inactive" @selected($state === 'inactive')>Paused</option>
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $state !== 'all' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.miniapps.promotions') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($promotions->total()) }} promotions</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Promotion</th>
                        <th>Business</th>
                        <th>Code</th>
                        <th>Window</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($promotions as $promotion)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $promotion->title }}</div>
                                <div class="cell-sub">{{ $promotion->discount_label ?: 'No discount label' }}</div>
                            </td>
                            <td class="cell-sub">
                                @if ($promotion->business)
                                    <a href="{{ route('admin.miniapps.businesses.show', $promotion->business_id) }}">{{ $promotion->business->name }}</a>
                                @else
                                    Platform-wide
                                @endif
                            </td>
                            <td class="cell-sub mono">{{ $promotion->code ?: '—' }}</td>
                            <td class="cell-sub">
                                {{ $promotion->starts_at?->format('M j, Y') ?? 'Any time' }}
                                –
                                {{ $promotion->ends_at?->format('M j, Y') ?? 'No end' }}
                            </td>
                            <td>
                                @if (! $promotion->is_active)
                                    <span class="badge is-gray">Paused</span>
                                @elseif ($promotion->ends_at !== null && $promotion->ends_at->isPast())
                                    <span class="badge is-red">Expired</span>
                                @elseif ($promotion->starts_at !== null && $promotion->starts_at->isFuture())
                                    <span class="badge is-amber">Scheduled</span>
                                @else
                                    <span class="badge is-green">Active</span>
                                @endif
                            </td>
                            <td>
                                <div class="profile-actions">
                                    <form method="POST" action="{{ route('admin.miniapps.promotions.toggle', $promotion) }}">
                                        @csrf
                                        @method('PATCH')
                                        <button class="btn btn-sm" type="submit">{{ $promotion->is_active ? 'Pause' : 'Activate' }}</button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.miniapps.promotions.destroy', $promotion) }}" onsubmit="return confirm('Delete this promotion?');">
                                        @csrf
                                        @method('DELETE')
                                        <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No promotions match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $promotions])
        </div>
    </section>
@endsection
