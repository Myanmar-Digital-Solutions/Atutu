<?php

namespace App\Modules\Wellness\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use App\Modules\Wellness\Http\Resources\WellnessAppointmentResource;
use App\Modules\Wellness\Models\WellnessAppointment;
use App\Modules\Wellness\Models\WellnessService;
use App\Modules\Wellness\Models\WellnessVenue;
use App\Modules\Wellness\Services\WellnessBookingService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class WellnessAppointmentController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(WellnessAppointment::STATUSES)],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);

        $appointments = $request->user()
            ->wellnessAppointments()
            ->with(['venue', 'service'])
            ->when(isset($validated['status']), fn (Builder $query) => $query->where('status', $validated['status']))
            ->when(isset($validated['before_id']), fn (Builder $query) => $query->where('id', '<', (int) $validated['before_id']))
            ->latest('id')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => $appointments
                ->map(fn (WellnessAppointment $appointment) => (new WellnessAppointmentResource($appointment))->resolve($request))
                ->all(),
            'meta' => [
                'next_before_id' => $appointments->count() === $limit ? $appointments->last()->id : null,
            ],
        ]);
    }

    public function providerIndex(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(WellnessAppointment::STATUSES)],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);
        $user = $request->user();

        $appointments = WellnessAppointment::query()
            ->with(['venue', 'service', 'guest'])
            ->when(! $user->isAdmin(), fn (Builder $query) => $query->where('provider_user_id', $user->id))
            ->when(isset($validated['status']), fn (Builder $query) => $query->where('status', $validated['status']))
            ->when(isset($validated['date']), fn (Builder $query) => $query->whereDate('appointment_date', $validated['date']))
            ->when(isset($validated['before_id']), fn (Builder $query) => $query->where('id', '<', (int) $validated['before_id']))
            ->latest('id')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => $appointments
                ->map(fn (WellnessAppointment $appointment) => (new WellnessAppointmentResource($appointment))->resolve($request))
                ->all(),
            'meta' => [
                'next_before_id' => $appointments->count() === $limit ? $appointments->last()->id : null,
            ],
        ]);
    }

    public function store(Request $request, WellnessVenue $venue, WellnessBookingService $wellness): JsonResponse
    {
        abort_unless($venue->isPublished(), 404);

        $validated = $request->validate([
            'service_id' => ['required', 'integer'],
            'appointment_date' => ['required', 'date_format:Y-m-d'],
            'start_time' => ['required', 'date_format:H:i'],
            'guest_name' => ['nullable', 'string', 'max:120'],
            'guest_phone' => ['nullable', 'string', 'max:30'],
            'guest_email' => ['nullable', 'email', 'max:190'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        /** @var WellnessService $service */
        $service = $venue->services()->whereKey($validated['service_id'])->firstOrFail();

        $appointment = $wellness->create($request->user(), $venue, $service, $validated);

        return response()->json(
            (new WellnessAppointmentResource($appointment))->resolve($request),
            201,
        );
    }

    public function show(Request $request, WellnessAppointment $appointment): JsonResponse
    {
        $this->authorizeView($request->user(), $appointment);

        $appointment->load(['venue', 'service']);

        return response()->json(
            (new WellnessAppointmentResource($appointment))->resolve($request),
        );
    }

    public function cancel(Request $request, WellnessAppointment $appointment, WellnessBookingService $wellness): JsonResponse
    {
        $user = $request->user();
        $isAdmin = $user->isAdmin();

        abort_unless($appointment->isGuest($user) || $isAdmin, 403);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:300'],
        ]);

        $cancelled = $wellness->cancel($appointment, $user, $validated['reason'] ?? null, $isAdmin);

        return response()->json(
            (new WellnessAppointmentResource($cancelled->load(['venue', 'service'])))->resolve($request),
        );
    }

    public function checkIn(Request $request, WellnessAppointment $appointment, WellnessBookingService $wellness): JsonResponse
    {
        $this->authorizeProvider($request->user(), $appointment);

        $checked = $wellness->checkIn($appointment, $request->user());

        return response()->json(
            (new WellnessAppointmentResource($checked->load(['venue', 'service'])))->resolve($request),
        );
    }

    public function complete(Request $request, WellnessAppointment $appointment, WellnessBookingService $wellness): JsonResponse
    {
        $this->authorizeProvider($request->user(), $appointment);

        $completed = $wellness->complete($appointment, $request->user());

        return response()->json(
            (new WellnessAppointmentResource($completed->load(['venue', 'service'])))->resolve($request),
        );
    }

    private function authorizeView(User $user, WellnessAppointment $appointment): void
    {
        abort_unless(
            $appointment->isGuest($user) || $appointment->isProvider($user) || $user->isAdmin(),
            404,
        );
    }

    private function authorizeProvider(User $user, WellnessAppointment $appointment): void
    {
        abort_unless($appointment->isProvider($user) || $user->isAdmin(), 403);
    }
}
