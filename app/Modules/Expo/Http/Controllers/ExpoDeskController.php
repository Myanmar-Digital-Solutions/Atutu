<?php

namespace App\Modules\Expo\Http\Controllers;

use App\Modules\Expo\Models\ExpoAnnouncement;
use App\Modules\Expo\Models\ExpoBooth;
use App\Modules\Expo\Models\ExpoEvent;
use App\Modules\Expo\Models\ExpoExhibitor;
use App\Modules\Expo\Models\ExpoHall;
use App\Modules\Expo\Models\ExpoVisit;
use App\Modules\Expo\Support\ExpoDesk;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The organiser and hall-staff side: the live board, the booth status wall, and the
 * announcements that appear on every visitor screen within a minute.
 *
 * Every method opens by proving the caller runs this fair, because the desk can move
 * money-adjacent things — a booth from available to sold, a public notice to pinned.
 */
class ExpoDeskController extends Controller
{
    public function __construct(private readonly ExpoDesk $desk) {}

    /**
     * GET /api/v1/expo/desk
     */
    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->desk->mine($request->user())]);
    }

    /**
     * GET /api/v1/expo/desk/{slug}/pulse
     */
    public function pulse(Request $request, string $slug): JsonResponse
    {
        $event = $this->authorised($request, $slug);

        if (! $event instanceof ExpoEvent) {
            return $event;
        }

        return response()->json([
            'data' => $this->desk->pulse(
                $event,
                preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query('date'))
                    ? (string) $request->query('date')
                    : null,
            ),
        ]);
    }

    /**
     * GET /api/v1/expo/desk/{slug}/floor
     *
     * The booth wall as staff see it: the same stands as the visitor plan, plus the note
     * a hall manager wrote for the team. The public payload is cached for two minutes and
     * carries no note, so the desk reads its own and nobody's internal note leaks out.
     */
    public function floor(Request $request, string $slug): JsonResponse
    {
        $event = $this->authorised($request, $slug);

        if (! $event instanceof ExpoEvent) {
            return $event;
        }

        $halls = ExpoHall::query()
            ->where('expo_event_id', $event->id)
            ->where('is_active', true)
            ->orderBy('position')
            ->get();

        $booths = ExpoBooth::query()
            ->where('expo_event_id', $event->id)
            ->where('is_active', true)
            ->orderBy('expo_hall_id')
            ->orderBy('code')
            ->get();

        $exhibitors = ExpoExhibitor::query()
            ->where('expo_event_id', $event->id)
            ->pluck('name', 'id');

        return response()->json(['data' => [
            'slug' => $event->slug,
            'halls' => $halls
                ->map(fn (ExpoHall $hall): array => [
                    'id' => $hall->id,
                    'code' => $hall->code,
                    'name' => $hall->name,
                    'name_myanmar' => $hall->name_myanmar,
                    'booths' => $booths
                        ->where('expo_hall_id', $hall->id)
                        ->map(fn (ExpoBooth $booth): array => [
                            'id' => $booth->id,
                            'code' => $booth->code,
                            'label' => $booth->label ?: ($exhibitors[$booth->expo_exhibitor_id] ?? null),
                            'status' => $booth->status,
                            'kind' => $booth->kind,
                            'size_sqm' => $booth->size_sqm === null ? null : (float) $booth->size_sqm,
                            'staff_note' => $booth->staff_note,
                            'rent_amount' => $booth->rent_amount,
                        ])
                        ->values()
                        ->all(),
                ])
                ->values()
                ->all(),
        ]]);
    }

    /**
     * PATCH /api/v1/expo/desk/{slug}/booths/{booth}
     *
     * The one write a floor manager makes a hundred times a day: this stand is now
     * occupied, this one is sold, this one is empty again.
     */
    public function booth(Request $request, string $slug, ExpoBooth $booth): JsonResponse
    {
        $event = $this->authorised($request, $slug);

        if (! $event instanceof ExpoEvent) {
            return $event;
        }

        if ((int) $booth->expo_event_id !== (int) $event->id) {
            return response()->json(['message' => 'That booth is not in this fair.'], 404);
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in(ExpoBooth::STATUSES)],
            'staff_note' => ['nullable', 'string', 'max:200'],
        ]);

        $booth->update($validated);

        return response()->json(['data' => [
            'id' => $booth->id,
            'code' => $booth->code,
            'status' => $booth->status,
        ]]);
    }

    /**
     * POST /api/v1/expo/desk/{slug}/announcements
     */
    public function announce(Request $request, string $slug): JsonResponse
    {
        $event = $this->authorised($request, $slug);

        if (! $event instanceof ExpoEvent) {
            return $event;
        }

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:191'],
            'title_myanmar' => ['nullable', 'string', 'max:191'],
            'body' => ['required', 'string', 'max:2000'],
            'body_myanmar' => ['nullable', 'string', 'max:2000'],
            'kind' => ['nullable', Rule::in(ExpoAnnouncement::KINDS)],
            'is_pinned' => ['nullable', 'boolean'],
            'is_urgent' => ['nullable', 'boolean'],
            'publish' => ['nullable', 'boolean'],
        ]);

        $note = ExpoAnnouncement::create($validated + [
            'expo_event_id' => $event->id,
            'author_user_id' => $request->user()->id,
            // Written on the venue's clock because the visibility check compares against
            // it: storing the server's UTC wall time would hide a morning notice for hours.
            'published_at' => ($validated['publish'] ?? true) ? $event->localNow()->format('Y-m-d H:i:s') : null,
        ]);

        return response()->json(['data' => ['id' => $note->id]], 201);
    }

    /**
     * POST /api/v1/expo/desk/{slug}/gate
     *
     * A staff scan of a visitor's booth or session code, recorded as a visit with the
     * staff member attached, so a stand's traffic can be told apart from browsing.
     */
    public function gate(Request $request, string $slug): JsonResponse
    {
        $event = $this->authorised($request, $slug, scanning: true);

        if (! $event instanceof ExpoEvent) {
            return $event;
        }

        $validated = $request->validate([
            'booth_code' => ['required_without:exhibitor_id', 'nullable', 'string', 'max:30'],
            'exhibitor_id' => ['required_without:booth_code', 'nullable', 'integer'],
        ]);

        $booth = isset($validated['booth_code'])
            ? ExpoBooth::query()
                ->where('expo_event_id', $event->id)
                ->where('code', $validated['booth_code'])
                ->first()
            : null;

        if (! $booth && ! isset($validated['exhibitor_id'])) {
            return response()->json(['message' => 'No booth by that code.'], 404);
        }

        ExpoVisit::record($event->id, array_filter([
            'target_kind' => ExpoVisit::TARGET_BOOTH,
            'expo_hall_id' => $booth?->expo_hall_id,
            'expo_booth_id' => $booth?->id,
            'expo_exhibitor_id' => $booth?->expo_exhibitor_id ?? ($validated['exhibitor_id'] ?? null),
            'entry' => ExpoVisit::ENTRY_QR,
            'source' => 'gate:'.$request->user()->id,
            'visitor_token' => ExpoVisit::issueVisitorToken(),
            'user_id' => $request->user()->id,
        ], static fn ($value): bool => $value !== null));

        return response()->json(['data' => [
            'counted' => true,
            'booth' => $booth?->code,
            'exhibitor' => $booth?->label,
        ]], 202);
    }

    private function authorised(Request $request, string $slug, bool $scanning = false): ExpoEvent|JsonResponse
    {
        $event = ExpoEvent::query()->where('slug', $slug)->first();
        $user = $request->user();

        if ($event === null) {
            return response()->json(['message' => 'Unknown fair.'], 404);
        }

        $allowed = $scanning ? $this->desk->mayScan($event, $user) : $this->desk->manageable($event, $user);

        if (! $allowed) {
            return response()->json(['message' => 'You do not run this fair.'], 403);
        }

        return $event;
    }
}
