<?php

namespace App\Modules\Expo\Http\Controllers;

use App\Modules\Expo\Models\ExpoBooth;
use App\Modules\Expo\Models\ExpoEvent;
use App\Modules\Expo\Models\ExpoExhibitor;
use App\Modules\Expo\Models\ExpoVisit;
use App\Modules\Expo\Support\ExpoCatalog;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The expo data a phone or a browser reads with no account at all.
 *
 * Nothing here returns a member's identity, an exhibitor's private contact details, or
 * a booth's rent: the same payloads are printed on stand signage, so whatever leaves
 * this controller is treated as public.
 */
class ExpoPublicController extends Controller
{
    public function __construct(private readonly ExpoCatalog $catalog) {}

    /**
     * GET /api/v1/expo
     */
    public function index(Request $request): JsonResponse
    {
        $fairs = ExpoEvent::query()
            ->published()
            ->when($request->query('open'), fn ($query) => $query->open())
            ->orderByRaw('case when starts_at <= ? and ends_at >= ? then 0 else 1 end', [now(), now()])
            ->orderBy('starts_at')
            ->limit(30)
            ->get();

        return response()->json([
            'data' => $fairs->map(fn (ExpoEvent $event): array => [
                'slug' => $event->slug,
                'name' => $event->name,
                'name_myanmar' => $event->name_myanmar,
                'tagline' => $event->tagline,
                'city' => $event->city,
                'venue_name' => $event->venue_name,
                'starts_at' => $event->starts_at?->toIso8601String(),
                'ends_at' => $event->ends_at?->toIso8601String(),
                'theme_color' => $event->theme_color,
                'hero_image_url' => ExpoCatalog::media($event->hero_image_url),
                'is_open_now' => $event->isOpenNow(),
            ])->values(),
        ]);
    }

    /**
     * GET /api/v1/expo/{slug}
     */
    public function show(string $slug): JsonResponse
    {
        $event = ExpoEvent::query()->published()->where('slug', $slug)->first();

        if ($event === null) {
            return response()->json(['message' => 'This fair is not published.'], 404);
        }

        $event->increment('views_count');

        return response()->json($this->catalog->payload($event));
    }

    /**
     * GET /api/v1/expo/{slug}/search?q=
     */
    public function search(Request $request, string $slug): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['required', 'string', 'max:80'],
            'limit' => ['nullable', 'integer', 'between:1,40'],
        ]);

        $event = ExpoEvent::query()->published()->where('slug', $slug)->first();

        if ($event === null) {
            return response()->json(['message' => 'This fair is not published.'], 404);
        }

        return response()->json([
            'data' => $this->catalog->search(
                $event,
                (string) $validated['q'],
                (int) ($validated['limit'] ?? 20),
            ),
        ]);
    }

    /**
     * POST /api/v1/expo/{slug}/visit
     *
     * The floor-traffic counter. A visitor is whoever the browser says it is, keyed by a
     * random token that browser made up, so the platform stores a number rather than a
     * person — and a phone that refuses the beacon loses nothing on screen.
     */
    public function beacon(Request $request, string $slug): JsonResponse
    {
        $validated = $request->validate([
            'target_kind' => ['nullable', Rule::in([
                ExpoVisit::TARGET_PAGE,
                ExpoVisit::TARGET_HALL,
                ExpoVisit::TARGET_BOOTH,
                ExpoVisit::TARGET_EXHIBITOR,
                ExpoVisit::TARGET_SESSION,
                ExpoVisit::TARGET_SEARCH,
            ])],
            'hall_id' => ['nullable', 'integer'],
            'booth_id' => ['nullable', 'integer'],
            'exhibitor_id' => ['nullable', 'integer'],
            'entry' => ['nullable', Rule::in([ExpoVisit::ENTRY_WEB, ExpoVisit::ENTRY_APP, ExpoVisit::ENTRY_QR])],
            'source' => ['nullable', 'string', 'max:60'],
            'visitor_token' => ['nullable', 'string', 'regex:/^[a-z0-9]{8,40}$/'],
        ]);

        $event = ExpoEvent::query()->published()->where('slug', $slug)->first();

        if ($event === null) {
            return response()->json(['message' => 'This fair is not published.'], 404);
        }

        $booth = isset($validated['booth_id'])
            ? ExpoBooth::query()->where('expo_event_id', $event->id)->find((int) $validated['booth_id'])
            : null;

        $exhibitor = isset($validated['exhibitor_id'])
            ? ExpoExhibitor::query()->where('expo_event_id', $event->id)->find((int) $validated['exhibitor_id'])
            : null;

        ExpoVisit::record($event->id, array_filter([
            'target_kind' => $validated['target_kind'] ?? ExpoVisit::TARGET_PAGE,
            'expo_hall_id' => $booth?->expo_hall_id ?? (isset($validated['hall_id']) ? (int) $validated['hall_id'] : null),
            'expo_booth_id' => $booth?->id,
            'expo_exhibitor_id' => $exhibitor?->id ?? $booth?->expo_exhibitor_id,
            'entry' => $validated['entry'] ?? ExpoVisit::ENTRY_WEB,
            'source' => $validated['source'] ?? null,
            'visitor_token' => $validated['visitor_token'] ?? null,
            'user_id' => optional($request->user())->id,
        ], static fn ($value): bool => $value !== null));

        return response()->json(['data' => ['counted' => true]], 202);
    }
}
