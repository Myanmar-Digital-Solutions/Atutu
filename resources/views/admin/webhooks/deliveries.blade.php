@extends('admin.layouts.app')

@section('title', 'Webhook deliveries')
@section('heading', 'Webhooks')
@section('subheading', 'Outbound integration attempts, signatures and retries')

@section('content')
    @include('admin.webhooks.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Deliveries</span>
            <span class="stat-value">{{ number_format((int) $stats->sum()) }}</span>
            <span class="stat-hint">All outbound attempts</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Delivered</span>
            <span class="stat-value">{{ number_format((int) ($stats['delivered'] ?? 0)) }}</span>
            <span class="stat-hint">2xx responses</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Pending</span>
            <span class="stat-value">{{ number_format((int) ($stats['pending'] ?? 0)) }}</span>
            <span class="stat-hint">Waiting for retry</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Failed</span>
            <span class="stat-value">{{ number_format((int) ($stats['failed'] ?? 0)) }}</span>
            <span class="stat-hint">Need attention</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.webhooks.deliveries') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search id, event or URL">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    <option value="pending" @selected($status === 'pending')>Pending</option>
                    <option value="delivered" @selected($status === 'delivered')>Delivered</option>
                    <option value="failed" @selected($status === 'failed')>Failed</option>
                </select>
                <select class="select" name="event" onchange="this.form.submit()">
                    <option value="">All events</option>
                    @foreach ($events as $option)
                        <option value="{{ $option }}" @selected($event === $option)>{{ $option }}</option>
                    @endforeach
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== 'all' || $event !== '')
                    <a class="btn btn-muted" href="{{ route('admin.webhooks.deliveries') }}">Reset</a>
                @endif
            </form>
            <div style="display:flex;align-items:center;gap:8px;">
                <a class="btn btn-sm" href="{{ route('admin.webhooks.deliveries.export', request()->query()) }}">Export CSV</a>
                <span class="badge is-gray">{{ number_format($deliveries->total()) }} deliveries</span>
            </div>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Delivery</th>
                        <th>Endpoint</th>
                        <th>Status</th>
                        <th class="num">Attempts</th>
                        <th>Result</th>
                        <th>Created</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($deliveries as $delivery)
                        @php($configured = in_array($delivery->url, $configuredUrls, true))
                        <tr data-href="{{ route('admin.webhooks.show', $delivery) }}">
                            <td>
                                <div class="cell-main">
                                    <a href="{{ route('admin.webhooks.show', $delivery) }}">#{{ $delivery->id }}</a>
                                    · {{ $delivery->event }}
                                </div>
                                <div class="cell-sub mono">{{ $delivery->payload['id'] ?? '—' }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ \Illuminate\Support\Str::limit($delivery->url, 48) }}</div>
                                @unless ($configured)
                                    <div class="cell-sub">Endpoint is no longer configured</div>
                                @endunless
                            </td>
                            <td>
                                <span class="badge {{ $delivery->status === 'delivered' ? 'is-green' : ($delivery->status === 'failed' ? 'is-violet' : 'is-amber') }}">
                                    {{ ucfirst($delivery->status) }}
                                </span>
                            </td>
                            <td class="num">{{ number_format($delivery->attempts) }}</td>
                            <td class="cell-sub">
                                @if ($delivery->response_status !== null)
                                    HTTP {{ $delivery->response_status }}
                                @elseif ($delivery->error)
                                    {{ \Illuminate\Support\Str::limit($delivery->error, 60) }}
                                @else
                                    —
                                @endif
                                @if ($delivery->delivered_at)
                                    <div style="margin-top: 1px;">{{ $delivery->delivered_at->format('M j, H:i') }}</div>
                                @endif
                            </td>
                            <td class="cell-sub">{{ $delivery->created_at?->format('M j, Y H:i') }}</td>
                            <td>
                                @if ($delivery->status === 'failed')
                                    <form method="POST" action="{{ route('admin.webhooks.retry', $delivery) }}">
                                        @csrf
                                        <button class="btn btn-sm" type="submit">Retry</button>
                                    </form>
                                @else
                                    <a class="btn btn-sm btn-muted" href="{{ route('admin.webhooks.show', $delivery) }}">Inspect</a>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No webhook deliveries match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $deliveries])
        </div>
    </section>
@endsection
