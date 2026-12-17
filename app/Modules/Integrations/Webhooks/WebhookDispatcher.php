<?php

namespace App\Modules\Integrations\Webhooks;

use App\Modules\Integrations\Outbox\Outbox;
use App\Modules\Integrations\Webhooks\Jobs\DeliverWebhook;
use App\Modules\Integrations\Webhooks\Models\WebhookDelivery;
use App\Modules\Suite\Support\BusinessSchema;
use App\Modules\Workflow\Models\WebhookEndpoint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class WebhookDispatcher
{
    public function __construct(private readonly Outbox $outbox) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function dispatch(string $event, array $payload): void
    {
        if ($this->outbox->enabled()) {
            $this->outbox->record($event, $payload);

            // Inline drain keeps synchronous semantics for the common case;
            // the durable row still guarantees recovery if anything dies
            // before or during delivery.
            if ($this->outbox->inline()) {
                $this->relay();
            }

            return;
        }

        $this->publish($event, $payload);
    }

    /**
     * Drain pending outbox events, publishing each through the normal delivery
     * path. Returns the number of events successfully handed to delivery.
     */
    public function relay(?int $limit = null): int
    {
        $limit = $limit ?? (int) config('atutu.outbox.relay_batch', 100);

        $events = $this->outbox->claim(max(1, $limit));
        $published = 0;

        foreach ($events as $event) {
            try {
                $this->publish($event->event, $event->payload ?? []);
                $this->outbox->markPublished($event);
                $published++;
            } catch (\Throwable $exception) {
                $this->outbox->markFailed($event, $exception->getMessage());
            }
        }

        return $published;
    }

    /**
     * Create a delivery row per matching endpoint and queue the HTTP attempt.
     * This is the actual side effect; the outbox relay calls it directly so
     * publishing never re-records into the outbox.
     *
     * @param  array<string, mixed>  $payload
     */
    public function publish(string $event, array $payload): void
    {
        foreach ($this->endpoints() as $endpoint) {
            $events = $endpoint['events'] ?? ['*'];

            if ($events !== ['*'] && ! in_array($event, $events, true)) {
                continue;
            }

            $delivery = WebhookDelivery::query()->create([
                'event' => $event,
                'url' => $endpoint['url'],
                'status' => 'pending',
                'attempts' => 0,
                'payload' => $payload + ['event' => $event, 'id' => (string) Str::ulid()],
                'endpoint_id' => $endpoint['endpoint_id'] ?? null,
                'workspace_id' => $endpoint['workspace_id'] ?? null,
            ]);

            try {
                DeliverWebhook::dispatch($delivery->id);
            } catch (\Throwable $exception) {
                // A synchronous queue surfaces failures inline; keep the
                // caller alive and leave the delivery retryable.
                $delivery->forceFill([
                    'status' => 'failed',
                    'attempts' => max(1, (int) $delivery->attempts),
                    'error' => mb_substr($exception->getMessage(), 0, 500),
                ])->save();

                Log::warning('Webhook dispatch failed.', [
                    'delivery_id' => $delivery->id,
                    'event' => $event,
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }

    /**
     * Re-queues a recorded delivery when its endpoint is still configured.
     * The original row is reused so attempts and history stay in one place.
     */
    public function retry(WebhookDelivery $delivery): bool
    {
        $endpoint = $this->endpointFor($delivery->url, $delivery->event);

        if ($endpoint === null) {
            return false;
        }

        $delivery->forceFill([
            'status' => 'pending',
            'attempts' => 0,
            'response_status' => null,
            'error' => null,
            'delivered_at' => null,
        ])->save();

        try {
            DeliverWebhook::dispatch($delivery->id);
        } catch (\Throwable $exception) {
            $delivery->forceFill([
                'status' => 'failed',
                'error' => mb_substr($exception->getMessage(), 0, 500),
            ])->save();

            Log::warning('Webhook retry failed.', [
                'delivery_id' => $delivery->id,
                'error' => $exception->getMessage(),
            ]);
        }

        return true;
    }

    /**
     * @return array{url: string, secret: string, events?: list<string>}|null
     */
    private function endpointFor(string $url, string $event): ?array
    {
        foreach ($this->endpoints() as $endpoint) {
            if ($endpoint['url'] !== $url) {
                continue;
            }

            $events = $endpoint['events'] ?? ['*'];

            if ($events !== ['*'] && ! in_array($event, $events, true)) {
                return null;
            }

            return $endpoint;
        }

        return null;
    }

    /**
     * @return list<array{url: string, secret: string, events?: list<string>, endpoint_id?: int, workspace_id?: int}>
     */
    private function endpoints(): array
    {
        $configured = config('services.webhooks.endpoints', []);

        $endpoints = is_array($configured)
            ? array_values(array_filter(
                $configured,
                static fn ($endpoint) => is_array($endpoint)
                    && is_string($endpoint['url'] ?? null)
                    && $endpoint['url'] !== ''
                    && is_string($endpoint['secret'] ?? null)
                    && $endpoint['secret'] !== '',
            ))
            : [];

        return array_merge($endpoints, $this->workspaceEndpoints());
    }

    /**
     * Endpoints a workspace subscribed through the platform, read from the
     * database so a workspace can add one without a deploy. The row keeps only
     * the SHA-256 of the workspace's secret, so these deliveries are not
     * HMAC-signed — the delivery row records which endpoint sent them instead.
     *
     * @return list<array{url: string, secret: string, events?: list<string>, endpoint_id?: int, workspace_id?: int}>
     */
    private function workspaceEndpoints(): array
    {
        if (! Schema::connection(BusinessSchema::CONNECTION)->hasTable('webhook_endpoints')) {
            return [];
        }

        return WebhookEndpoint::query()
            ->active()
            ->get()
            ->filter(fn ($endpoint) => is_string($endpoint->url) && $endpoint->url !== '')
            ->map(fn ($endpoint) => [
                'url' => $endpoint->url,
                'secret' => (string) $endpoint->secret_hash,
                'events' => $endpoint->events ?? ['*'],
                'endpoint_id' => (int) $endpoint->id,
                'workspace_id' => (int) $endpoint->workspace_id,
            ])
            ->values()
            ->all();
    }
}
