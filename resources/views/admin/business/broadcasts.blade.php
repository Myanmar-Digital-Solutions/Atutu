@extends('admin.layouts.app')

@section('title', 'Business broadcasts')
@section('heading', 'Business accounts')
@section('subheading', 'Vendor broadcasts, scheduled sends and delivery results')

@section('content')
    @include('admin.business.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Sent this month</span>
            <span class="stat-value">{{ number_format($stats['broadcasts_sent']) }}</span>
            <span class="stat-hint">Delivered to customers</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Scheduled</span>
            <span class="stat-value">{{ number_format($stats['broadcasts_scheduled']) }}</span>
            <span class="stat-hint">Waiting for dispatch</span>
        </div>
        <div class="stat">
            <span class="stat-label">Drafts</span>
            <span class="stat-value">{{ number_format($stats['broadcasts_draft']) }}</span>
            <span class="stat-hint">Not queued yet</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Failed</span>
            <span class="stat-value">{{ number_format($stats['broadcasts_failed']) }}</span>
            <span class="stat-hint">All-time delivery failures</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.business.broadcasts.index') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search title, vendor or owner">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    @foreach (\App\Modules\BusinessAccounts\Models\BusinessBroadcast::STATUSES as $option)
                        <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== 'all')
                    <a class="btn btn-muted" href="{{ route('admin.business.broadcasts.index') }}">Reset</a>
                @endif
            </form>
            <a class="btn btn-sm" href="{{ route('admin.business.index') }}">Overview</a>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Broadcast</th>
                        <th>Audience</th>
                        <th>Status</th>
                        <th class="num">Reach</th>
                        <th>Sent / scheduled</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($broadcasts as $broadcast)
                        @php($badge = match ($broadcast->status) {
                            \App\Modules\BusinessAccounts\Models\BusinessBroadcast::STATUS_SENT => 'is-green',
                            \App\Modules\BusinessAccounts\Models\BusinessBroadcast::STATUS_SCHEDULED => 'is-blue',
                            \App\Modules\BusinessAccounts\Models\BusinessBroadcast::STATUS_FAILED => 'is-red',
                            \App\Modules\BusinessAccounts\Models\BusinessBroadcast::STATUS_CANCELLED => 'is-amber',
                            default => 'is-gray',
                        })
                        <tr>
                            <td>
                                <div class="cell-main">{{ $broadcast->title }}</div>
                                <div class="cell-sub">{{ $broadcast->vendor?->name ?? 'Vendor #'.$broadcast->vendor_id }} · {{ $broadcast->user?->displayName() }}</div>
                            </td>
                            <td>{{ \Illuminate\Support\Str::headline((string) $broadcast->audience) }}</td>
                            <td>
                                <span class="badge {{ $badge }}">{{ ucfirst($broadcast->status) }}</span>
                                @if ($broadcast->failure_reason)
                                    <div class="cell-sub">{{ $broadcast->failure_reason }}</div>
                                @endif
                            </td>
                            <td class="num">
                                {{ number_format((int) $broadcast->sent_count) }} <span class="cell-sub">/ {{ number_format((int) $broadcast->audience_count) }}</span>
                            </td>
                            <td>
                                @if ($broadcast->sent_at)
                                    <div class="cell-main">{{ $broadcast->sent_at->format('M j, Y H:i') }}</div>
                                    <div class="cell-sub">Sent</div>
                                @elseif ($broadcast->scheduled_for)
                                    <div class="cell-main">{{ $broadcast->scheduled_for->format('M j, Y H:i') }}</div>
                                    <div class="cell-sub">{{ $broadcast->scheduled_for->diffForHumans() }}</div>
                                @else
                                    <span class="cell-sub">—</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="empty">No broadcasts match these filters.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $broadcasts])
        </div>
    </section>
@endsection
