<?php

namespace App\Modules\MiniApps\Platform;

use App\Modules\MiniApps\Models\MiniAppConnection;
use App\Modules\MiniApps\Models\MiniAppIntent;
use App\Modules\MiniApps\Support\Manifest\ManifestRegistry;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The only way one mini app asks another mini app to do something.
 *
 * A module never imports a sibling's models or services to charge a wallet or open
 * a thread. It names a capability, and this broker checks the manifest contract,
 * the operator's connection switch, the payload schema and the rate limit before
 * the provider's handler runs — then records the outcome.
 */
class CapabilityBroker
{
    public function __construct(
        private readonly ManifestRegistry $manifests,
        private readonly CapabilityRegistry $handlers,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function invoke(
        string $capability,
        array $payload = [],
        ?\App\Modules\Users\Models\User $actor = null,
        ?string $consumerSlug = null,
        ?string $idempotencyKey = null,
    ): CapabilityResult {
        return $this->call(CapabilityRequest::make(
            capability: $capability,
            payload: $payload,
            actor: $actor,
            consumerSlug: $consumerSlug,
            idempotencyKey: $idempotencyKey,
        ));
    }

    public function call(CapabilityRequest $request): CapabilityResult
    {
        $capability = $request->capability;
        $startedAt = microtime(true);

        $authorised = $this->authorise($request);

        if ($authorised !== null) {
            $this->record($request, $authorised, $startedAt);

            return $authorised;
        }

        $handler = $this->handlers->handlerFor($capability);

        if ($handler === null) {
            $result = CapabilityResult::failed("Capability [{$capability}] has no handler registered.", 500);
            $this->record($request, $result, $startedAt);

            return $result;
        }

        if ($replay = $this->replay($request)) {
            $this->record($request, $replay, $startedAt);

            return $replay;
        }

        if ($throttled = $this->throttle($request)) {
            $this->record($request, $throttled, $startedAt);

            return $throttled;
        }

        try {
            $request->validate($handler->rules());
        } catch (ValidationException $exception) {
            $result = CapabilityResult::failed(
                'The payload for ['.$capability.'] is invalid.',
                422,
                ['errors' => $exception->errors()],
            );
            $this->record($request, $result, $startedAt);

            return $result;
        }

        $result = $this->guarded($request, function () use ($handler, $request): CapabilityResult {
            return $handler->handle($request);
        });

        $this->record($request, $result, $startedAt);

        return $result;
    }

    /**
     * Manifest contract plus the operator's connection switch.
     */
    private function authorise(CapabilityRequest $request): ?CapabilityResult
    {
        $capability = $request->capability;
        $provider = $this->manifests->providerFor($capability);

        if ($provider === null) {
            return CapabilityResult::denied("Capability [{$capability}] is not published by any mini app.", 404);
        }

        $consumerSlug = $request->consumerSlug;

        if ($consumerSlug !== null) {
            $consumer = $this->manifests->find($consumerSlug);

            if ($consumer === null) {
                return CapabilityResult::denied("Mini app [{$consumerSlug}] is not registered.", 404);
            }

            $allowed = $consumerSlug === $provider->slug()
                || in_array($capability, $consumer->consumes(), true);

            if (! $allowed) {
                return CapabilityResult::denied(
                    "Mini app [{$consumerSlug}] does not declare [{$capability}] as a capability it consumes.",
                );
            }
        }

        $paused = MiniAppConnection::query()
            ->where('capability', $capability)
            ->where('status', '!=', MiniAppConnection::STATUS_ACTIVE)
            ->where(function ($query) use ($consumerSlug): void {
                $query->whereNull('consumer_slug');

                if ($consumerSlug !== null) {
                    $query->orWhere('consumer_slug', $consumerSlug);
                }
            })
            ->first();

        if ($paused !== null) {
            $note = $paused->note ? ' '.$paused->note : '';
            $caller = $consumerSlug ?? 'all apps';

            return CapabilityResult::denied("The connection [{$caller}] -> [{$capability}] is paused.$note", 409);
        }

        return null;
    }

    /**
     * A stored result for a key that was already honoured.
     */
    private function replay(CapabilityRequest $request): ?CapabilityResult
    {
        $key = $request->idempotencyKey;

        if ($key === null || $key === '') {
            return null;
        }

        // Only a call that took effect defines what the key stands for. Refused and
        // failed attempts are logged, but they must not hijack the key so that a
        // legitimate retry is suddenly read as a different operation.
        $honoured = MiniAppIntent::query()
            ->where('idempotency_key', $key)
            ->whereIn('status', [MiniAppIntent::STATUS_SUCCEEDED, MiniAppIntent::STATUS_DUPLICATE])
            ->latest('id')
            ->first();

        if ($honoured === null) {
            return null;
        }

        if ($honoured->fingerprint !== $request->fingerprint()) {
            return CapabilityResult::denied(
                "Idempotency key [{$key}] already stands for [{$honoured->capability}].",
                409,
            );
        }

        return CapabilityResult::replayed(
            is_array($honoured->result) ? $honoured->result : [],
            'Duplicate request replayed from intent '.$honoured->reference.'.',
        );
    }

    private function throttle(CapabilityRequest $request): ?CapabilityResult
    {
        $perMinute = (int) config('atutu.platform.intent_per_minute', 60);
        $key = 'platform-intent:'.($request->actor?->id ?? 'guest').':'.$request->capability;

        if (RateLimiter::tooManyAttempts($key, max(1, $perMinute))) {
            return CapabilityResult::failed('Too many cross-app requests. Try again shortly.', 429);
        }

        RateLimiter::hit($key, 60);

        return null;
    }

    /**
     * Money calls get a lock so the same idempotency key cannot run twice at once.
     */
    private function guarded(CapabilityRequest $request, callable $run): CapabilityResult
    {
        $key = $request->idempotencyKey;

        if ($key === null || $key === '') {
            return $this->run($request, $run);
        }

        // `Cache::store()` hands back a Repository, which never reports itself as a
        // LockProvider, so the contract check has to look at the store underneath it.
        $store = Cache::store(config('atutu.platform.lock_store') ?: null)->getStore();

        if (! $store instanceof LockProvider) {
            return $this->run($request, $run);
        }

        $lock = $store->lock('platform-intent:'.$request->capability.':'.$key, (int) config('atutu.platform.lock_seconds', 30));

        if (! $lock->get()) {
            return CapabilityResult::failed('The same request is already being processed.', 409);
        }

        try {
            return $this->run($request, $run);
        } finally {
            $lock->release();
        }
    }

    private function run(CapabilityRequest $request, callable $run): CapabilityResult
    {
        try {
            return $run();
        } catch (ValidationException $exception) {
            return CapabilityResult::failed(
                'The payload for ['.$request->capability.'] is invalid.',
                422,
                ['errors' => $exception->errors()],
            );
        } catch (Throwable $exception) {
            Log::error('Cross-app capability failed.', [
                'capability' => $request->capability,
                'consumer' => $request->consumerSlug,
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);

            $reason = config('app.debug')
                ? $exception->getMessage()
                : 'The capability could not be completed.';

            return CapabilityResult::failed($reason !== '' ? $reason : 'The capability could not be completed.', 422, [
                'exception' => $exception::class,
            ]);
        }
    }

    private function record(CapabilityRequest $request, CapabilityResult $result, float $startedAt): MiniAppIntent
    {
        $provider = $this->manifests->find(explode('.', $request->capability)[0]);

        $attributes = [
            'reference' => 'mai_'.Str::ulid(),
            'user_id' => $request->actor?->id,
            'consumer_slug' => $request->consumerSlug,
            'provider_slug' => $provider?->slug(),
            'capability' => $request->capability,
            'payload' => MiniAppIntent::redact($request->payload),
            'idempotency_key' => $request->idempotencyKey,
            'fingerprint' => $request->fingerprint(),
            'status' => $result->status,
            'message' => Str::limit($result->message, 500),
            'result' => $result->succeeded() ? $result->data : null,
            'error' => $result->error === null ? null : Str::limit($result->error, 500),
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'request_id' => $request->requestId,
            'financial' => (bool) ($provider?->isFinancial() ?? false),
        ];

        // Every attempt gets its own row, including the ones the broker refused, so
        // the trail of a key is readable instead of being overwritten by its retry.
        return MiniAppIntent::query()->create($attributes);
    }
}
