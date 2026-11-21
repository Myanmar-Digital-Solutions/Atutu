<?php

namespace App\Modules\Cinema\Http\Controllers;

use App\Modules\Cinema\Http\Resources\CinemaShowtimeResource;
use App\Modules\Cinema\Models\CinemaShowtime;
use App\Modules\Cinema\Models\CinemaWaitlistEntry;
use App\Modules\Cinema\Services\CinemaTicketingService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CinemaWaitlistController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(CinemaWaitlistEntry::STATUSES)],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);

        $entries = $request->user()
            ->cinemaWaitlist()
            ->with(['showtime.movie', 'showtime.venue'])
            ->when(
                isset($validated['status']),
                fn ($query) => $query->where('status', $validated['status']),
                fn ($query) => $query->whereIn('status', [CinemaWaitlistEntry::STATUS_WAITING, CinemaWaitlistEntry::STATUS_NOTIFIED]),
            )
            ->when(isset($validated['before_id']), fn ($query) => $query->where('id', '<', (int) $validated['before_id']))
            ->latest('id')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => $entries
                ->map(fn (CinemaWaitlistEntry $entry): array => $this->present($entry, $request))
                ->all(),
            'meta' => [
                'next_before_id' => $entries->count() === $limit ? $entries->last()->id : null,
            ],
        ]);
    }

    public function store(Request $request, CinemaShowtime $showtime, CinemaTicketingService $cinema): JsonResponse
    {
        $validated = $request->validate([
            'quantity' => ['nullable', 'integer', 'min:1', 'max:'.(int) config('atutu.cinema.max_per_order', 8)],
        ]);

        $entry = $cinema->joinWaitlist(
            $request->user(),
            $showtime,
            (int) ($validated['quantity'] ?? 1),
        );

        $entry->load(['showtime.movie', 'showtime.venue']);

        return response()->json([
            'data' => $this->present($entry, $request),
            'message' => 'You are on the waitlist. We will notify you when seats open up.',
        ], 201);
    }

    public function destroy(Request $request, CinemaShowtime $showtime, CinemaTicketingService $cinema): JsonResponse
    {
        $removed = $cinema->leaveWaitlist($request->user(), $showtime);

        return response()->json([
            'data' => [
                'showtime_id' => (int) $showtime->id,
                'removed' => $removed,
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(CinemaWaitlistEntry $entry, Request $request): array
    {
        return [
            'id' => $entry->id,
            'quantity' => (int) $entry->quantity,
            'status' => $entry->status,
            'notified_at' => optional($entry->notified_at)->toIso8601String(),
            'converted_at' => optional($entry->converted_at)->toIso8601String(),
            'showtime' => $entry->showtime !== null
                ? (new CinemaShowtimeResource($entry->showtime))->resolve($request)
                : null,
            'created_at' => optional($entry->created_at)->toIso8601String(),
        ];
    }
}
