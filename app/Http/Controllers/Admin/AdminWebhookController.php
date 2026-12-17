<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Integrations\Webhooks\Models\WebhookDelivery;
use App\Modules\Integrations\Webhooks\WebhookDispatcher;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminWebhookController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(): View
    {
        $counts = $this->statusCounts();
        $total = (int) $counts->sum();
        $delivered = (int) $counts->get('delivered', 0);

        return view('admin.webhooks.index', [
            'counts' => $counts,
            'total' => $total,
            'successRate' => $total > 0 ? (int) round($delivered / $total * 100) : null,
            'endpoints' => $this->endpointStats($this->configuredEndpoints()),
            'recentFailures' => WebhookDelivery::query()
                ->where('status', 'failed')
                ->latest('id')
                ->limit(6)
                ->get(),
            'eventCount' => WebhookDelivery::query()->distinct()->count('event'),
        ]);
    }

    public function deliveries(Request $request): View
    {
        $status = (string) $request->query('status', 'all');
        $event = trim((string) $request->query('event'));
        $search = trim((string) $request->query('q'));

        if (! in_array($status, ['all', 'pending', 'delivered', 'failed'], true)) {
            $status = 'all';
        }

        $deliveries = $this->filteredDeliveries($request)
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $events = WebhookDelivery::query()
            ->select('event')
            ->distinct()
            ->orderBy('event')
            ->pluck('event');

        $configuredUrls = collect($this->configuredEndpoints())->pluck('url')->all();

        $stats = $this->statusCounts();

        return view('admin.webhooks.deliveries', compact(
            'deliveries',
            'events',
            'search',
            'event',
            'status',
            'configuredUrls',
            'stats',
        ));
    }

    public function exportDeliveries(Request $request, AuditLogger $audit): StreamedResponse
    {
        $rows = $this->filteredDeliveries($request)
            ->latest('id')
            ->cursor()
            ->map(fn (WebhookDelivery $delivery) => [
                $delivery->id,
                $delivery->event,
                $delivery->url,
                $delivery->status,
                (int) $delivery->attempts,
                $delivery->response_status,
                $delivery->error,
                $delivery->delivered_at?->toDateTimeString(),
                $delivery->created_at?->toDateTimeString(),
            ]);

        $audit->log('admin.webhook_deliveries_exported', $request->user(), null, [
            'status' => $request->query('status'),
            'event' => $request->query('event'),
        ]);

        return $this->csvDownload(
            'atutu-webhook-deliveries-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Event', 'Endpoint', 'Status', 'Attempts', 'Response status', 'Error', 'Delivered at', 'Created'],
            $rows,
        );
    }

    private function filteredDeliveries(Request $request): Builder
    {
        $status = (string) $request->query('status', 'all');
        $event = trim((string) $request->query('event'));
        $search = trim((string) $request->query('q'));

        if (! in_array($status, ['all', 'pending', 'delivered', 'failed'], true)) {
            $status = 'all';
        }

        return WebhookDelivery::query()
            ->when($status !== 'all', fn ($query) => $query->where('status', $status))
            ->when($event !== '', fn ($query) => $query->where('event', $event))
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('url', 'like', "%{$search}%")
                        ->orWhere('event', 'like', "%{$search}%")
                        ->orWhere('id', 'like', "%{$search}%");
                });
            });
    }

    public function failed(): View
    {
        return view('admin.webhooks.failed', [
            'deliveries' => WebhookDelivery::query()
                ->where('status', 'failed')
                ->latest('id')
                ->paginate(100),
            'stats' => $this->statusCounts(),
        ]);
    }

    public function endpoints(): View
    {
        $configured = $this->configuredEndpoints();
        $urls = array_column($configured, 'url');

        $retired = WebhookDelivery::query()
            ->when($urls !== [], fn ($query) => $query->whereNotIn('url', $urls))
            ->selectRaw('url, COUNT(*) as total, MAX(created_at) as last_at')
            ->groupBy('url')
            ->orderByDesc('total')
            ->get()
            ->map(fn ($row) => [
                'url' => (string) $row->url,
                'total' => (int) $row->total,
                'last_at' => $row->last_at ? Carbon::parse($row->last_at) : null,
            ])
            ->all();

        return view('admin.webhooks.endpoints', [
            'endpoints' => $this->endpointStats($configured),
            'retired' => $retired,
        ]);
    }

    public function events(): View
    {
        $events = WebhookDelivery::query()
            ->selectRaw("event, COUNT(*) as total,
                SUM(CASE WHEN status = 'delivered' THEN 1 ELSE 0 END) as delivered,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed,
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending,
                MAX(created_at) as last_at")
            ->groupBy('event')
            ->orderByDesc('total')
            ->get()
            ->map(fn ($row) => [
                'event' => (string) $row->event,
                'total' => (int) $row->total,
                'delivered' => (int) $row->delivered,
                'failed' => (int) $row->failed,
                'pending' => (int) $row->pending,
                'last_at' => $row->last_at ? Carbon::parse($row->last_at) : null,
            ])
            ->all();

        return view('admin.webhooks.events', compact('events'));
    }

    public function show(WebhookDelivery $delivery): View
    {
        $configuredUrls = collect(config('services.webhooks.endpoints', []))
            ->filter(fn ($endpoint) => is_array($endpoint))
            ->map(fn (array $endpoint) => (string) ($endpoint['url'] ?? ''))
            ->filter()
            ->values()
            ->all();

        return view('admin.webhooks.show', [
            'delivery' => $delivery,
            'configured' => in_array($delivery->url, $configuredUrls, true),
        ]);
    }

    public function retry(
        Request $request,
        WebhookDelivery $delivery,
        WebhookDispatcher $dispatcher,
        AuditLogger $audit,
    ): RedirectResponse {
        if ($delivery->status !== 'failed') {
            return back()->with(
                'status',
                'Webhook #'.$delivery->id.' is '.$delivery->status.'; only failed deliveries can be retried.',
            );
        }

        if (! $dispatcher->retry($delivery)) {
            return back()->with(
                'status',
                'Webhook #'.$delivery->id.' could not be retried: its endpoint is not configured or no longer subscribes to '.$delivery->event.'.',
            );
        }

        $audit->log('admin.webhook_retried', $request->user(), $delivery, [
            'event' => $delivery->event,
            'url' => $delivery->url,
        ]);

        return back()->with('status', 'Webhook #'.$delivery->id.' re-queued.');
    }

    /**
     * @return Collection<string, int>
     */
    private function statusCounts(): Collection
    {
        return WebhookDelivery::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($total) => (int) $total);
    }

    /**
     * @return list<array{url: string, events: list<string>}>
     */
    private function configuredEndpoints(): array
    {
        return collect(config('services.webhooks.endpoints', []))
            ->filter(fn ($endpoint) => is_array($endpoint) && (string) ($endpoint['url'] ?? '') !== '')
            ->map(fn (array $endpoint) => [
                'url' => (string) $endpoint['url'],
                'events' => array_values(array_map('strval', (array) ($endpoint['events'] ?? ['*']))),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  list<array{url: string, events: list<string>}>  $configured
     * @return list<array<string, mixed>>
     */
    private function endpointStats(array $configured): array
    {
        $urls = array_column($configured, 'url');

        if ($urls === []) {
            return [];
        }

        $totals = WebhookDelivery::query()
            ->whereIn('url', $urls)
            ->selectRaw("url, COUNT(*) as total,
                SUM(CASE WHEN status = 'delivered' THEN 1 ELSE 0 END) as delivered,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed,
                MAX(created_at) as last_at")
            ->groupBy('url')
            ->get()
            ->keyBy('url');

        $lastStatuses = WebhookDelivery::query()
            ->whereIn('url', $urls)
            ->latest('id')
            ->get(['url', 'status'])
            ->unique('url')
            ->pluck('status', 'url');

        return array_map(function (array $endpoint) use ($totals, $lastStatuses): array {
            $stats = $totals->get($endpoint['url']);

            return [
                'url' => $endpoint['url'],
                'events' => $endpoint['events'],
                'total' => (int) ($stats->total ?? 0),
                'delivered' => (int) ($stats->delivered ?? 0),
                'failed' => (int) ($stats->failed ?? 0),
                'last_at' => $stats?->last_at ? Carbon::parse($stats->last_at) : null,
                'last_status' => $lastStatuses->get($endpoint['url']),
            ];
        }, $configured);
    }
}
