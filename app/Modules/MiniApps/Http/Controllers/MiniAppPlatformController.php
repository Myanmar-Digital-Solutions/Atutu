<?php

namespace App\Modules\MiniApps\Http\Controllers;

use App\Modules\MiniApps\Models\MiniAppConnection;
use App\Modules\MiniApps\Platform\CapabilityBroker;
use App\Modules\MiniApps\Platform\CapabilityRegistry;
use App\Modules\MiniApps\Platform\CapabilityRequest;
use App\Modules\MiniApps\Platform\CrossAppSearchService;
use App\Modules\MiniApps\Platform\EntitlementService;
use App\Modules\MiniApps\Platform\RelatedService;
use App\Modules\MiniApps\Support\Manifest\ManifestRegistry;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The platform's own HTTP surface.
 *
 * Nothing here is module-specific: the answers come from the manifests and the
 * capability registry, so a mini app that adds a manifest or a handler appears on
 * these endpoints without a route change.
 */
class MiniAppPlatformController extends Controller
{
    public function __construct(
        private readonly ManifestRegistry $manifests,
        private readonly CapabilityRegistry $capabilities,
        private readonly CapabilityBroker $broker,
        private readonly RelatedService $related,
        private readonly CrossAppSearchService $search,
        private readonly EntitlementService $entitlements,
    ) {}

    /**
     * Every manifest, in launcher order, as the machine-readable contract.
     */
    public function manifest(): JsonResponse
    {
        return response()->json([
            'data' => array_values(array_map(
                static fn ($manifest): array => $manifest->toArray(),
                $this->manifests->all(),
            )),
            'meta' => [
                'count' => count($this->manifests->all()),
                'problems' => $this->manifests->problems(),
            ],
        ]);
    }

    public function show(string $app): JsonResponse
    {
        $manifest = $this->manifests->find($app);

        if ($manifest === null) {
            return response()->json([
                'message' => "Mini app [{$app}] is not registered.",
            ], 404);
        }

        return response()->json(['data' => $manifest->toArray()]);
    }

    /**
     * What each published capability is, who answers it and who may call it.
     */
    public function capabilities(): JsonResponse
    {
        $rows = [];

        foreach ($this->manifests->all() as $manifest) {
            foreach ($manifest->provides() as $capability) {
                $rows[] = [
                    'capability' => $capability,
                    'provider' => $manifest->slug(),
                    'financial' => $manifest->isFinancial(),
                    'handled' => $this->capabilities->has($capability),
                    'consumers' => $this->manifests->consumersOf($capability),
                ];
            }
        }

        return response()->json([
            'data' => $rows,
            'meta' => [
                'limit_per_minute' => (int) config('atutu.platform.intent_per_minute', 60),
                'lock_seconds' => (int) config('atutu.platform.lock_seconds', 30),
            ],
        ]);
    }

    public function related(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'entity' => ['required', 'string', 'max:80', Rule::in($this->knownEntities())],
            'id' => ['required', 'integer', 'min:1'],
        ]);

        return response()->json([
            'data' => $this->related->for(
                $request->user(),
                $validated['entity'],
                (int) $validated['id'],
            ),
        ]);
    }

    public function search(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:80'],
            'apps' => ['nullable', 'string', 'max:200'],
        ]);

        $apps = array_values(array_filter(array_map(
            static fn (string $slug): string => trim($slug),
            explode(',', (string) ($validated['apps'] ?? '')),
        )));

        $unknown = array_diff($apps, $this->manifests->slugs());

        if ($unknown !== []) {
            return response()->json([
                'message' => 'Unknown mini app: '.implode(', ', $unknown).'.',
            ], 422);
        }

        return response()->json([
            'data' => $this->search->search($validated['q'], $apps),
        ]);
    }

    /**
     * The member's flattened rank across every app that grants one.
     */
    public function entitlement(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->entitlements->for($request->user())->toArray(),
        ]);
    }

    /**
     * The single door a phone uses to ask one mini app to do something in another.
     */
    public function intent(Request $request, string $app): JsonResponse
    {
        $consumer = $this->manifests->find($app);

        if ($consumer === null) {
            return response()->json([
                'message' => "Mini app [{$app}] is not registered.",
            ], 404);
        }

        $validated = $request->validate([
            'capability' => ['required', 'string', 'max:120'],
            'payload' => ['nullable', 'array'],
        ]);

        $user = $request->user();
        $payload = $validated['payload'] ?? [];

        // The broker trusts its caller, so this is where a phone is fenced in: an
        // ordinary member may only ever act as themselves.
        if (array_key_exists('user_id', $payload) && (int) $payload['user_id'] !== (int) $user->id) {
            abort_unless($user->isAdmin(), 403, 'A member may not run a capability as another member.');
        }

        $result = $this->broker->call(CapabilityRequest::make(
            capability: $validated['capability'],
            payload: $payload,
            actor: $user,
            consumerSlug: $consumer->slug(),
            requestId: trim((string) $request->header('X-Request-Id', '')) ?: null,
            idempotencyKey: trim((string) $request->header('Idempotency-Key', '')) ?: null,
        ));

        if ($result->succeeded()) {
            return response()->json(['data' => $result->toArray()], $result->httpStatus);
        }

        // Anything else is an error the envelope should present as one: the broker's
        // reason becomes `error.message`, the field failures become
        // `error.details.fields`, and the machine-readable status survives in
        // `error.details.status`.
        $status = $result->httpStatus === 200 ? 422 : $result->httpStatus;

        return response()->json(array_filter([
            'message' => $result->message,
            'status' => $result->status,
            'errors' => $result->context['errors'] ?? null,
        ], static fn ($value): bool => $value !== null), $status);
    }

    /**
     * The declared edges with the operator's switch on each one.
     */
    public function connections(): JsonResponse
    {
        $rows = MiniAppConnection::query()
            ->orderBy('capability')
            ->orderBy('consumer_slug')
            ->get()
            ->map(static fn (MiniAppConnection $edge): array => [
                'id' => $edge->id,
                'capability' => $edge->capability,
                'provider' => $edge->provider_slug,
                'consumer' => $edge->consumer_slug,
                'status' => (string) $edge->status,
                'note' => $edge->note,
                'paused_at' => $edge->paused_at?->toIso8601String(),
                'paused_by' => $edge->paused_by,
            ])
            ->all();

        return response()->json(['data' => $rows]);
    }

    public function pause(Request $request, MiniAppConnection $connection): JsonResponse
    {
        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $connection->fill([
            'status' => MiniAppConnection::STATUS_PAUSED,
            'note' => $validated['note'] ?? null,
            'paused_at' => now(),
            'paused_by' => $request->user()->id,
        ])->save();

        return $this->connectionResponse($connection, 'Connection paused.');
    }

    public function resume(MiniAppConnection $connection): JsonResponse
    {
        $connection->fill([
            'status' => MiniAppConnection::STATUS_ACTIVE,
            'paused_at' => null,
            'paused_by' => null,
        ])->save();

        return $this->connectionResponse($connection, 'Connection resumed.');
    }

    private function connectionResponse(MiniAppConnection $connection, string $message): JsonResponse
    {
        return response()->json([
            'data' => [
                'id' => $connection->id,
                'capability' => $connection->capability,
                'consumer' => $connection->consumer_slug,
                'status' => (string) $connection->status,
                'note' => $connection->note,
            ],
            'message' => $message,
        ]);
    }

    /**
     * @return list<string>
     */
    private function knownEntities(): array
    {
        $entities = [];

        foreach ($this->manifests->all() as $manifest) {
            $entities = array_merge($entities, $manifest->entities());
        }

        sort($entities);

        return array_values(array_unique($entities));
    }
}
