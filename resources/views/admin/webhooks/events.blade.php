@extends('admin.layouts.app')

@section('title', 'Webhook events')
@section('heading', 'Webhooks')
@section('subheading', 'Delivery volume and success rate per event')

@section('content')
    @include('admin.webhooks.partials.tabs')

    @php($eventRows = collect($events))

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Event types</span>
            <span class="stat-value">{{ number_format($eventRows->count()) }}</span>
            <span class="stat-hint">Topics with deliveries</span>
        </div>
        <div class="stat">
            <span class="stat-label">Deliveries</span>
            <span class="stat-value">{{ number_format((int) $eventRows->sum('total')) }}</span>
            <span class="stat-hint">All attempts</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Delivered</span>
            <span class="stat-value">{{ number_format((int) $eventRows->sum('delivered')) }}</span>
            <span class="stat-hint">Successful deliveries</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Failed</span>
            <span class="stat-value">{{ number_format((int) $eventRows->sum('failed')) }}</span>
            <span class="stat-hint">{{ number_format((int) $eventRows->sum('pending')) }} pending</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Event catalog</h2>
            <span class="badge is-gray">{{ number_format(count($events)) }} events</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Event</th>
                        <th class="num">Deliveries</th>
                        <th class="num">Delivered</th>
                        <th class="num">Failed</th>
                        <th class="num">Pending</th>
                        <th class="num">Success rate</th>
                        <th>Last seen</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($events as $row)
                        @php($rate = $row['total'] > 0 ? (int) round($row['delivered'] / $row['total'] * 100) : null)
                        <tr>
                            <td class="mono">{{ $row['event'] }}</td>
                            <td class="num">{{ number_format($row['total']) }}</td>
                            <td class="num">{{ number_format($row['delivered']) }}</td>
                            <td class="num">
                                @if ($row['failed'] > 0)
                                    <a href="{{ route('admin.webhooks.deliveries', ['event' => $row['event'], 'status' => 'failed']) }}">{{ number_format($row['failed']) }}</a>
                                @else
                                    {{ number_format($row['failed']) }}
                                @endif
                            </td>
                            <td class="num">{{ number_format($row['pending']) }}</td>
                            <td class="num">{{ $rate === null ? '—' : $rate.'%' }}</td>
                            <td class="cell-sub">{{ $row['last_at']?->format('M j, Y H:i') ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No webhook events recorded yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
