@php
    $webhookFailed = \App\Modules\Integrations\Webhooks\Models\WebhookDelivery::query()
        ->where('status', 'failed')
        ->count();
    $webhookEndpoints = collect(config('services.webhooks.endpoints', []))
        ->filter(fn ($endpoint) => is_array($endpoint) && (string) ($endpoint['url'] ?? '') !== '')
        ->count();
    $webhookEvents = \App\Modules\Integrations\Webhooks\Models\WebhookDelivery::query()
        ->distinct()
        ->count('event');

    $webhookTabs = [
        ['route' => 'admin.webhooks.index', 'label' => 'Overview', 'active' => request()->routeIs('admin.webhooks.index'), 'count' => null],
        ['route' => 'admin.webhooks.deliveries', 'label' => 'Deliveries', 'active' => request()->routeIs([
            'admin.webhooks.deliveries',
            'admin.webhooks.show',
        ]), 'count' => null],
        ['route' => 'admin.webhooks.failed', 'label' => 'Failed & retries', 'active' => request()->routeIs('admin.webhooks.failed'), 'count' => $webhookFailed],
        ['route' => 'admin.webhooks.endpoints', 'label' => 'Endpoints', 'active' => request()->routeIs('admin.webhooks.endpoints'), 'count' => $webhookEndpoints],
        ['route' => 'admin.webhooks.events', 'label' => 'Events', 'active' => request()->routeIs('admin.webhooks.events'), 'count' => $webhookEvents],
        ['route' => 'admin.webhooks.settings', 'label' => 'Settings', 'active' => request()->routeIs('admin.webhooks.settings'), 'count' => null],
    ];
@endphp

<nav class="tabs" aria-label="Webhook sections">
    @foreach ($webhookTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route']) }}">
            {{ $tab['label'] }}
            @if ($tab['count'] !== null && (int) $tab['count'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['count']) }}</span>
            @endif
        </a>
    @endforeach
</nav>
