@extends('admin.layouts.app')

@section('title', 'Webhook endpoints')
@section('heading', 'Webhooks')
@section('subheading', 'Configured receivers, their event subscriptions and delivery health')

@section('content')
    @include('admin.webhooks.partials.tabs')

    @php($endpointRows = collect($endpoints))

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Endpoints</span>
            <span class="stat-value">{{ number_format($endpointRows->count()) }}</span>
            <span class="stat-hint">Configured receivers</span>
        </div>
        <div class="stat">
            <span class="stat-label">Deliveries</span>
            <span class="stat-value">{{ number_format((int) $endpointRows->sum('total')) }}</span>
            <span class="stat-hint">All attempts</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Delivered</span>
            <span class="stat-value">{{ number_format((int) $endpointRows->sum('delivered')) }}</span>
            <span class="stat-hint">Successful responses</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Failed</span>
            <span class="stat-value">{{ number_format((int) $endpointRows->sum('failed')) }}</span>
            <span class="stat-hint">Across all endpoints</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Configured endpoints</h2>
            <div style="display: flex; gap: 8px;">
                <span class="badge is-gray">{{ number_format(count($endpoints)) }} active</span>
                <a class="btn btn-sm" href="{{ route('admin.settings.show', 'integrations') }}">Manage endpoints</a>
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
                                    <div class="cell-sub">Last attempt {{ $endpoint['last_at']->format('M j, Y H:i') }}</div>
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

    @if ($retired !== [])
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Retired endpoints</h2>
                <span class="badge is-gray">{{ number_format(count($retired)) }} removed</span>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Endpoint</th>
                            <th class="num">Deliveries</th>
                            <th>Last seen</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($retired as $endpoint)
                            <tr>
                                <td>
                                    <div class="cell-main mono" style="word-break: break-all;">{{ $endpoint['url'] }}</div>
                                    <div class="cell-sub">No longer configured; retries are unavailable.</div>
                                </td>
                                <td class="num">{{ number_format($endpoint['total']) }}</td>
                                <td class="cell-sub">{{ $endpoint['last_at']?->format('M j, Y H:i') ?? '—' }}</td>
                                <td><span class="badge is-gray">Retired</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
@endsection
