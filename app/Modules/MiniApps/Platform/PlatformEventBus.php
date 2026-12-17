<?php

namespace App\Modules\MiniApps\Platform;

use App\Modules\Integrations\Services\IntegrationEventBridge;
use App\Modules\MiniApps\Contracts\MiniAppModule;
use App\Modules\MiniApps\Models\MiniAppEventLog;
use App\Modules\MiniApps\Models\MiniAppIntent;
use App\Modules\MiniApps\Platform\Contracts\PlatformEventSubscriber;
use App\Modules\MiniApps\Support\Manifest\ManifestRegistry;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Delivers the facts mini apps publish to one another.
 *
 * Publishing is fire-and-forget from the caller's point of view: a subscriber that
 * throws is logged and skipped, never rolled back into the writer's transaction.
 * Every delivery attempt is recorded so an integration can be proved after the fact.
 *
 * Each fact is also handed to the integration bridge, so the same statement that
 * moves an app inside Atutu reaches webhook partners through the durable outbox.
 */
class PlatformEventBus
{
    /**
     * @var array<string, list<class-string<PlatformEventSubscriber>>>
     */
    private array $index = [];

    public function __construct(
        private readonly ClassLocator $locator,
        private readonly ManifestRegistry $manifests,
        private readonly IntegrationEventBridge $integrations,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array{event: PlatformEvent, deliveries: list<array<string, mixed>>}
     */
    public function publish(string $name, array $payload = [], ?User $actor = null, ?string $sourceApp = null): array
    {
        $event = PlatformEvent::make($name, $payload, $actor, $sourceApp);

        return ['event' => $event, 'deliveries' => $this->dispatch($event)];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function dispatch(PlatformEvent $event): array
    {
        $deliveries = [];

        foreach ($this->subscribersFor($event->name) as $class) {
            $deliveries[] = $this->deliver($event, $class);
        }

        $this->integrations->event($event->name, [
            'platform_event_id' => $event->id,
            'source_app' => $event->sourceApp,
            'actor_id' => $event->actorId,
            'occurred_at' => $event->occurredAt->toIso8601String(),
            'payload' => $event->payload,
        ]);

        return $deliveries;
    }

    /**
     * The wiring as it stands: every fact an app says it tells, who listens, and
     * every listener that is waiting for a fact no app has said it tells.
     *
     * @return array{facts: list<array<string, mixed>>, unanswered: list<array<string, mixed>>}
     */
    public function graph(): array
    {
        $facts = [];
        $declared = [];

        foreach ($this->manifests->all() as $manifest) {
            foreach ($manifest->publishes() as $name) {
                $declared[] = $name;
                $facts[] = [
                    'event' => $name,
                    'app' => $manifest->slug(),
                    'subscribers' => array_map(
                        fn (string $class): array => [
                            'app' => $this->slugForClass($class),
                            'listener' => class_basename($class),
                        ],
                        $this->subscribersFor($name),
                    ),
                ];
            }
        }

        sort($facts);

        $unanswered = [];

        foreach ($this->subscriptions() as $name => $classes) {
            if (! in_array($name, $declared, true)) {
                $unanswered[] = [
                    'event' => $name,
                    'subscribers' => array_map(
                        fn (string $class): array => [
                            'app' => $this->slugForClass($class),
                            'listener' => class_basename($class),
                        ],
                        $classes,
                    ),
                ];
            }
        }

        return ['facts' => $facts, 'unanswered' => $unanswered];
    }

    /**
     * Every fact any module subscribes to, keyed by name.
     *
     * @return array<string, list<class-string<PlatformEventSubscriber>>>
     */
    public function subscriptions(): array
    {
        $map = [];

        foreach ($this->subscriberClasses() as $class) {
            $names = $this->subscriberNames($class);

            if ($names === []) {
                continue;
            }

            foreach ($names as $name) {
                $map[$name][] = $class;
            }
        }

        ksort($map);

        return $map;
    }

    /**
     * @return array<string, list<string>> fact name => the apps that publish it
     */
    public function publishedFacts(): array
    {
        $names = [];

        foreach ($this->manifests->all() as $manifest) {
            foreach ($manifest->publishes() as $name) {
                $names[$name][] = $manifest->slug();
            }
        }

        ksort($names);

        return $names;
    }

    /**
     * The subscribers that asked for this event, in module order.
     *
     * @return list<class-string<PlatformEventSubscriber>>
     */
    public function subscribersFor(string $name): array
    {
        if (isset($this->index[$name])) {
            return $this->index[$name];
        }

        $subscribers = [];

        foreach ($this->subscriberClasses() as $class) {
            $names = $this->subscriberNames($class);

            if (in_array($name, $names, true) || in_array('*', $names, true)) {
                $subscribers[] = $class;
            }
        }

        return $this->index[$name] = $subscribers;
    }

    /**
     * @return list<class-string<PlatformEventSubscriber>>
     */
    private function subscriberClasses(): array
    {
        return $this->locator->implementing(PlatformEventSubscriber::class, 'app/Modules/*/Platform/*.php');
    }

    /**
     * @param  class-string<PlatformEventSubscriber>  $class
     * @return list<string>
     */
    private function subscriberNames(string $class): array
    {
        return app($class)->subscribes();
    }

    /**
     * @return array<string, mixed>
     */
    private function deliver(PlatformEvent $event, string $class): array
    {
        $startedAt = microtime(true);
        $listener = app($class);
        $listenerSlug = $this->slugForClass($class);

        try {
            $listener->handle($event);
            $status = MiniAppEventLog::STATUS_DELIVERED;
            $error = null;
        } catch (Throwable $exception) {
            Log::warning('Mini app event subscriber failed.', [
                'event' => $event->name,
                'listener' => $class,
                'error' => $exception->getMessage(),
            ]);

            $status = MiniAppEventLog::STATUS_FAILED;
            $error = $exception->getMessage();
        }

        $duration = (int) round((microtime(true) - $startedAt) * 1000);

        if (config('atutu.platform.log_events', true)) {
            MiniAppEventLog::query()->create([
                'reference' => $event->id,
                'event' => $event->name,
                'publisher_slug' => $event->sourceApp,
                'listener_slug' => $listenerSlug,
                'listener' => class_basename($class),
                'actor_id' => $event->actorId,
                'payload' => MiniAppIntent::redact($event->payload),
                'status' => $status,
                'error' => $error === null ? null : substr($error, 0, 500),
                'duration_ms' => $duration,
            ]);
        }

        return [
            'listener' => class_basename($class),
            'app' => $listenerSlug,
            'status' => $status,
            'error' => $error,
            'duration_ms' => $duration,
        ];
    }

    private function slugForClass(string $class): ?string
    {
        $module = explode('\\', $class)[3] ?? null;

        if ($module === null) {
            return null;
        }

        foreach ($this->manifests->all() as $manifest) {
            if ($manifest instanceof MiniAppModule && strcasecmp($manifest->module(), $module) === 0) {
                return $manifest->slug();
            }
        }

        return null;
    }
}
