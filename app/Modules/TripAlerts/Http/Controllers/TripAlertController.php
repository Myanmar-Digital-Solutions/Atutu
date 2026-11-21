<?php

namespace App\Modules\TripAlerts\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\TripAlerts\Models\TripAlert;
use App\Modules\TripAlerts\Services\TripAlertService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TripAlertController extends Controller
{
    public function __construct(private readonly TripAlertService $alerts) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'between:1,100'],
            'context' => ['nullable', Rule::in(TripAlert::CONTEXTS)],
        ]);

        $alerts = $this->alerts->alertsFor(
            $request->user(),
            (int) ($validated['limit'] ?? 30),
            $validated['context'] ?? null,
        );

        return response()->json([
            'data' => $alerts->map(fn (TripAlert $alert) => $this->alerts->present($alert))->values()->all(),
            'count' => $alerts->count(),
            'active_count' => $alerts->where('status', TripAlert::STATUS_ACTIVE)->count(),
            'contexts' => TripAlert::CONTEXTS,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $bookingContext = in_array($request->input('context'), [
            TripAlert::CONTEXT_HIRE,
            TripAlert::CONTEXT_DINING,
            TripAlert::CONTEXT_MARKET,
            TripAlert::CONTEXT_DELIVERY,
            TripAlert::CONTEXT_CINEMA,
        ], true);

        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:120'],
            'transport' => ['nullable', Rule::in(TripAlert::TRANSPORTS)],
            'context' => ['nullable', Rule::in(TripAlert::CONTEXTS)],
            'audience' => ['nullable', Rule::in(TripAlert::AUDIENCES)],
            'source_type' => [
                'nullable',
                Rule::in(array_diff(TripAlert::SOURCE_TYPES, [TripAlert::SOURCE_TAXI_RIDE])),
                Rule::requiredIf($bookingContext),
            ],
            'source_id' => [Rule::requiredIf($bookingContext), 'nullable', 'integer', 'min:1'],
            'destination_label' => [$bookingContext ? 'nullable' : 'required', 'string', 'max:160'],
            'destination_lat' => [$bookingContext ? 'nullable' : 'required', 'numeric', 'between:-90,90'],
            'destination_lng' => [$bookingContext ? 'nullable' : 'required', 'numeric', 'between:-180,180'],
            'radius_m' => ['nullable', 'integer', 'between:100,5000'],
            'lead_m' => ['nullable', 'integer', 'between:0,10000'],
            'expires_in_minutes' => ['nullable', 'integer', 'between:10,720'],
            // Ownership and ride state are checked in the service so a caller
            // cannot probe which ride ids exist through an `exists` rule.
            'ride_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $alert = $this->alerts->create($request->user(), $validated);

        return response()->json([
            'alert' => $this->alerts->present($alert),
            'message' => $alert->context === TripAlert::CONTEXT_TRAVEL
                ? 'Arrival alert set. Keep Atutu open for the reminder.'
                : 'Customer alert set. We will notify you as the booking progresses.',
        ], 201);
    }

    public function destroy(Request $request, TripAlert $alert): JsonResponse
    {
        abort_unless((int) $alert->user_id === (int) $request->user()->id, 404);

        $this->alerts->cancel($alert);

        return response()->json(['message' => 'Arrival alert cancelled.']);
    }

    /**
     * Location pings from the member's phone while an alert is active. The
     * taxi driver's trip pings and device location uploads are judged by the
     * same service, so this endpoint is the PWA's foreground path.
     */
    public function ping(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'accuracy' => ['nullable', 'numeric', 'min:0', 'max:100000'],
        ]);

        $result = $this->alerts->observeLocation(
            $request->user(),
            (float) $validated['latitude'],
            (float) $validated['longitude'],
        );

        $touched = TripAlert::query()
            ->whereIn('id', array_merge($result['approaching'], $result['arrived']))
            ->get()
            ->keyBy('id');

        return response()->json([
            'approaching' => collect($result['approaching'])
                ->map(fn (int $id) => $this->alerts->present($touched[$id]))
                ->values()
                ->all(),
            'arrived' => collect($result['arrived'])
                ->map(fn (int $id) => $this->alerts->present($touched[$id]))
                ->values()
                ->all(),
            'relayed' => (int) ($result['relayed'] ?? 0),
            'active_count' => TripAlert::query()
                ->where('user_id', $request->user()->id)
                ->where('status', TripAlert::STATUS_ACTIVE)
                ->count(),
        ]);
    }
}
