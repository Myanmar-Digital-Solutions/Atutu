@extends('admin.layouts.app')

@section('title', 'Failed webhooks')
@section('heading', 'Webhooks')
@section('subheading', 'Non-2xx or unreachable deliveries · automatic retries run every 10 minutes')

@section('content')
    @include('admin.webhooks.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-red">
            <span class="stat-label">Failed</span>
            <span class="stat-value">{{ number_format((int) ($stats['failed'] ?? 0)) }}</span>
            <span class="stat-hint">Non-2xx or unreachable</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Delivered</span>
            <span class="stat-value">{{ number_format((int) ($stats['delivered'] ?? 0)) }}</span>
            <span class="stat-hint">Healthy deliveries</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Pending</span>
            <span class="stat-value">{{ number_format((int) ($stats['pending'] ?? 0)) }}</span>
            <span class="stat-hint">Queued for retry</span>
        </div>
        <div class="stat">
            <span class="stat-label">Retry window</span>
            <span class="stat-value">10m</span>
            <span class="stat-hint">Automatic retry cadence</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Failed deliveries</h2>
            <span class="badge {{ $deliveries->total() > 0 ? 'is-violet' : 'is-gray' }}">
                {{ number_format($deliveries->total()) }} failed
            </span>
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
                    @forelse ($deliveries as $delivery)
                        <tr>
                            <td>
                                <div class="cell-main">
                                    <a href="{{ route('admin.webhooks.show', $delivery) }}">#{{ $delivery->id }}</a>
                                    · {{ $delivery->event }}
                                </div>
                                <div class="cell-sub mono">{{ $delivery->payload['id'] ?? '—' }}</div>
                            </td>
                            <td>
                                <div class="cell-sub mono" style="word-break: break-all;">{{ $delivery->url }}</div>
                            </td>
                            <td class="cell-sub">{{ \Illuminate\Support\Str::limit($delivery->error ?? 'No error recorded', 90) }}</td>
                            <td class="num">{{ number_format($delivery->attempts) }}</td>
                            <td class="cell-sub">{{ $delivery->created_at?->format('M j, Y H:i') }}</td>
                            <td>
                                <div style="display: flex; gap: 6px; justify-content: flex-end;">
                                    <a class="btn btn-sm btn-muted" href="{{ route('admin.webhooks.show', $delivery) }}">Inspect</a>
                                    <form method="POST" action="{{ route('admin.webhooks.retry', $delivery) }}">
                                        @csrf
                                        <button class="btn btn-sm" type="submit">Retry now</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No failed deliveries. Everything sent has been accepted.</td>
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
