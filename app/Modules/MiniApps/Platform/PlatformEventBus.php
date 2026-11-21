<?php

namespace App\Modules\MiniApps\Platform;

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
 */
class PlatformEventBus
{
    public function __construct(
        private readonly ClassLocator $locator,
        private readonly ManifestRegistry $manifests,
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

        return $deliveries;
    }

    /**
     * The subscribers that asked for this event, in module order.
     *
     * @return list<class-string<PlatformEventSubscriber>>
     */
    public function subscribersFor(string $name): array
    {
        $subscribers = [];

        foreach ($this->locator->classes('app/Modules/*/Platform/*.php') as $class) {
            if (! is_a($class, PlatformEventSubscriber::class, true)) {
                continue;
            }

            if (in_array($name, app($class)->subscribes(), true) || in_array('*', app($class)->subscribes(), true)) {
                $subscribers[] = $class;
            }
        }

        return $subscribers;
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
