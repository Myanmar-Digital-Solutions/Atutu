@extends('admin.layouts.app')

@section('title', 'Webhooks')
@section('heading', 'Webhooks')
@section('subheading', 'Outbound integration attempts, signatures and retries')

@section('content')
    @include('admin.webhooks.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Total deliveries</span>
            <span class="stat-value">{{ number_format($total) }}</span>
            <span class="stat-hint">Across {{ number_format($eventCount) }} event{{ $eventCount === 1 ? '' : 's' }}</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Delivered</span>
            <span class="stat-value">{{ number_format($counts['delivered'] ?? 0) }}</span>
            <span class="stat-hint">{{ $successRate === null ? 'No deliveries yet' : $successRate.'% success rate' }}</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Pending</span>
            <span class="stat-value">{{ number_format($counts['pending'] ?? 0) }}</span>
            <span class="stat-hint">Waiting for a queue worker</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Failed</span>
            <span class="stat-value">{{ number_format($counts['failed'] ?? 0) }}</span>
            <span class="stat-hint">Non-2xx or unreachable</span>
        </div>
        <div class="stat">
            <span class="stat-label">Endpoints</span>
            <span class="stat-value">{{ number_format(count($endpoints)) }}</span>
            <span class="stat-hint">Configured receivers</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Needs attention</h2>
            <a class="btn btn-sm" href="{{ route('admin.webhooks.failed') }}">All failed</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Delivery</th>
                        <th>Endpoint</th>
                        <th>Error</th>
                        <th class="num">Attempts</th>
                        <th>Last attempt</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($recentFailures as $failure)
                        <tr data-href="{{ route('admin.webhooks.show', $failure) }}">
                            <td>
                                <div class="cell-main">
                                    <a href="{{ route('admin.webhooks.show', $failure) }}">#{{ $failure->id }}</a>
                                    · {{ $failure->event }}
                                </div>
                                <div class="cell-sub mono">{{ $failure->payload['id'] ?? '—' }}</div>
                            </td>
                            <td>
                                <div class="cell-sub mono" style="word-break: break-all;">{{ $failure->url }}</div>
                            </td>
                            <td class="cell-sub">{{ \Illuminate\Support\Str::limit($failure->error ?? 'No error recorded', 72) }}</td>
                            <td class="num">{{ number_format($failure->attempts) }}</td>
                            <td class="cell-sub">{{ $failure->created_at?->format('M j, Y H:i') }}</td>
                            <td>
                                <div style="display: flex; gap: 6px; justify-content: flex-end;">
                                    <a class="btn btn-sm btn-muted" href="{{ route('admin.webhooks.show', $failure) }}">Inspect</a>
                                    <form method="POST" action="{{ route('admin.webhooks.retry', $failure) }}">
                                        @csrf
                                        <button class="btn btn-sm" type="submit">Retry</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">Nothing failing right now.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Endpoint health</h2>
            <div style="display: flex; gap: 8px;">
                <a class="btn btn-sm" href="{{ route('admin.webhooks.endpoints') }}">All endpoints</a>
                <a class="btn btn-sm btn-muted" href="{{ route('admin.settings.show', 'integrations') }}">Manage endpoints</a>
            </div>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Endpoint</th>
                        <th>Subscriptions</th>
                        <th class="num">Deliveries</th>
                        <th class="num">Delivered</th>
                        <th class="num">Failed</th>
                        <th>Last result</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($endpoints as $endpoint)
                        <tr>
                            <td>
                                <div class="cell-main mono" style="word-break: break-all;">{{ $endpoint['url'] }}</div>
                                @if ($endpoint['last_at'])
                                    <div class="cell-sub">Last attempt {{ $endpoint['last_at']->diffForHumans() }}</div>
                                @endif
                            </td>
                            <td>
                                @if (in_array('*', $endpoint['events'], true))
                                    <span class="badge is-blue">All events</span>
                                @else
                                    @foreach ($endpoint['events'] as $event)
                                        <span class="badge is-gray">{{ $event }}</span>
                                    @endforeach
                                @endif
                            </td>
                            <td class="num">{{ number_format($endpoint['total']) }}</td>
                            <td class="num">{{ number_format($endpoint['delivered']) }}</td>
                            <td class="num">{{ number_format($endpoint['failed']) }}</td>
                            <td>
                                @if ($endpoint['last_status'] === 'delivered')
                                    <span class="badge is-green">Delivered</span>
                                @elseif ($endpoint['last_status'] === 'failed')
                                    <span class="badge is-violet">Failed</span>
                                @elseif ($endpoint['last_status'] === 'pending')
                                    <span class="badge is-amber">Pending</span>
                                @else
                                    <span class="badge is-gray">No deliveries</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No webhook endpoints configured. Add them under Settings → Integrations.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
