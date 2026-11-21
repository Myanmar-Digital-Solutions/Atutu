@extends('admin.layouts.app')

@section('title', 'Webhook #'.$delivery->id)
@section('heading', 'Webhooks')
@section('subheading', 'Webhook delivery #'.$delivery->id.' · '.$delivery->event.' · '.$delivery->url)

@section('content')
    @include('admin.webhooks.partials.tabs')

    <div class="stat-grid">
        <div class="stat {{ $delivery->status === 'delivered' ? 'is-green' : ($delivery->status === 'failed' ? 'is-violet' : 'is-amber') }}">
            <span class="stat-label">Status</span>
            <span class="stat-value">{{ ucfirst($delivery->status) }}</span>
            <span class="stat-hint">{{ $delivery->delivered_at?->format('M j, Y H:i') ?? 'Not delivered' }}</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Attempts</span>
            <span class="stat-value">{{ number_format($delivery->attempts) }}</span>
            <span class="stat-hint">Including automatic retries</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Response</span>
            <span class="stat-value">{{ $delivery->response_status ?? '—' }}</span>
            <span class="stat-hint">{{ $configured ? 'Endpoint configured' : 'Endpoint removed' }}</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Created</span>
            <span class="stat-value">{{ $delivery->created_at?->format('H:i') }}</span>
            <span class="stat-hint">{{ $delivery->created_at?->format('M j, Y') }}</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2>Payload</h2>
            @if ($delivery->status === 'failed')
                <form method="POST" action="{{ route('admin.webhooks.retry', $delivery) }}">
                    @csrf
                    <button class="btn btn-sm" type="submit">Retry now</button>
                </form>
            @endif
        </div>
        <div class="panel-body">
            <pre class="mono" style="overflow-x: auto; white-space: pre-wrap;">{{ json_encode($delivery->payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>

            @if ($delivery->error)
                <h3 style="margin-top: 20px;">Last error</h3>
                <pre class="mono" style="overflow-x: auto; white-space: pre-wrap;">{{ $delivery->error }}</pre>
            @endif

            <p style="margin-top: 20px;">
                <a class="btn btn-muted" href="{{ route('admin.webhooks.deliveries') }}">Back to deliveries</a>
            </p>
        </div>
    </section>
@endsection
