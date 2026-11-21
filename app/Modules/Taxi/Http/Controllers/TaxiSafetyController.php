<?php

namespace App\Modules\Taxi\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Taxi\Models\TaxiSafetyContact;
use App\Modules\Taxi\Services\TaxiSafetyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TaxiSafetyController extends Controller
{
    public function contacts(Request $request, TaxiSafetyService $safety): JsonResponse
    {
        return response()->json([
            'data' => $safety->contacts($request->user())
                ->map(fn (TaxiSafetyContact $contact) => $this->contactPayload($contact))
                ->values()
                ->all(),
        ]);
    }

    public function storeContact(Request $request, TaxiSafetyService $safety): JsonResponse
    {
        $validated = $request->validate($this->contactRules());

        $contact = $safety->saveContact($request->user(), $validated);

        return response()->json(['contact' => $this->contactPayload($contact)], 201);
    }

    public function updateContact(Request $request, int $contact, TaxiSafetyService $safety): JsonResponse
    {
        $model = TaxiSafetyContact::query()
            ->where('user_id', $request->user()->id)
            ->findOrFail($contact);

        $validated = $request->validate($this->contactRules(sometimes: true));

        $model = $safety->saveContact($request->user(), $validated, $model);

        return response()->json(['contact' => $this->contactPayload($model)]);
    }

    public function destroyContact(Request $request, int $contact, TaxiSafetyService $safety): JsonResponse
    {
        $model = TaxiSafetyContact::query()
            ->where('user_id', $request->user()->id)
            ->findOrFail($contact);

        $safety->deleteContact($request->user(), $model);

        return response()->json(['deleted' => true]);
    }

    public function share(Request $request, int $ride, TaxiSafetyService $safety): JsonResponse
    {
        $validated = $request->validate([
            'minutes' => ['nullable', 'integer', 'min:5', 'max:1440'],
        ]);

        $model = TaxiRide::query()->findOrFail($ride);
        $share = $safety->startShare(
            $request->user(),
            $model,
            isset($validated['minutes']) ? (int) $validated['minutes'] : null,
        );

        return response()->json(['share' => $share]);
    }

    public function revokeShare(Request $request, int $ride, TaxiSafetyService $safety): JsonResponse
    {
        $model = TaxiRide::query()->findOrFail($ride);
        $share = $safety->revokeShare($request->user(), $model);

        return response()->json(['share' => $share, 'revoked' => true]);
    }

    public function sos(Request $request, TaxiSafetyService $safety): JsonResponse
    {
        $validated = $request->validate([
            'ride_id' => ['nullable', 'integer', 'exists:taxi_rides,id'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'message' => ['nullable', 'string', 'max:500'],
            'source' => ['nullable', 'string', 'max:20'],
        ]);

        $ride = isset($validated['ride_id'])
            ? TaxiRide::query()->with(['driver', 'rider'])->findOrFail($validated['ride_id'])
            : null;

        $result = $safety->triggerSos($request->user(), $ride, $validated);

        return response()->json($result, 201);
    }

    public function events(Request $request, TaxiSafetyService $safety): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json([
            'data' => $safety->events(
                $request->user(),
                (int) ($validated['limit'] ?? 20),
            )->map(fn ($event) => $safety->eventPayload($event))->values()->all(),
        ]);
    }

    public function publicShare(string $token, TaxiSafetyService $safety): JsonResponse
    {
        return response()->json([
            'trip' => $safety->publicShare($token),
            'server_time' => now()->toIso8601String(),
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function contactRules(bool $sometimes = false): array
    {
        $required = $sometimes ? ['sometimes', 'required'] : ['required'];

        return [
            'name' => [...$required, 'string', 'min:1', 'max:80'],
            'phone' => [...$required, 'string', 'min:3', 'max:40'],
            'relationship' => ['nullable', 'string', 'max:40'],
            'is_primary' => ['nullable', 'boolean'],
            'notify_on_ride' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function contactPayload(TaxiSafetyContact $contact): array
    {
        return [
            'id' => $contact->id,
            'name' => $contact->name,
            'phone' => $contact->phone,
            'relationship' => $contact->relationship,
            'is_primary' => (bool) $contact->is_primary,
            'notify_on_ride' => (bool) $contact->notify_on_ride,
            'created_at' => optional($contact->created_at)->toIso8601String(),
        ];
    }
}
