<?php

namespace App\Modules\Meetup\Http\Controllers;

use App\Modules\Meetup\Models\MeetupEvent;
use App\Modules\Meetup\Models\MeetupEventResponse;
use App\Modules\Meetup\Models\MeetupGroup;
use App\Modules\Meetup\Models\MeetupGroupMember;
use App\Modules\Meetup\Support\MeetupCategories;
use App\Modules\Meetup\Support\MeetupDiscovery;
use App\Modules\Meetup\Support\MeetupPayload;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shared\Support\LocationResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Browsing: the feed, the event list, the group list, and the map.
 *
 * These are the only public-facing reads in the vertical. A private group never appears
 * here — `MeetupGroup::scopeListable` excludes it — so nothing on this screen leaks.
 */
class MeetupDiscoverController extends Controller
{
    public function __construct(
        private readonly MeetupDiscovery $discovery,
        private readonly MeetupPayload $payload,
        private readonly LocationResolver $locations,
    ) {}

    /**
     * Everything the opening screen needs in one round trip.
     */
    public function feed(Request $request): JsonResponse
    {
        $user = $request->user();
        $place = $this->locations->resolve($request);
        $interests = $this->discovery->interests($user);

        $radius = (float) config('atutu.meetup.discover_radius_km', 30);

        $filters = [
            'latitude' => $place->latitude,
            'longitude' => $place->longitude,
            'radius_km' => $radius * 2,
            'limit' => (int) config('atutu.meetup.feed_limit', 12),
            'user' => $user,
        ];

        $events = $this->discovery->events($filters + ['sort' => 'distance']);

        return response()->json([
            'categories' => MeetupCategories::payload(),
            'interests' => $interests,
            'centre' => $place->hasCoordinates()
                ? ['lat' => $place->latitude, 'lng' => $place->longitude, 'source' => $place->source]
                : null,
            'city' => $place->city,
            'events' => $this->payload->events($events, $user),
            'nearby_groups' => $this->payload->groups($this->discovery->groups([
                'latitude' => $place->latitude,
                'longitude' => $place->longitude,
                'sort' => $place->hasCoordinates() ? 'distance' : 'members',
                'radius_km' => $radius * 2,
                'limit' => 8,
            ], $user), $user),
            'my_groups' => $user === null ? [] : $this->payload->groups(
                MeetupGroup::query()->with('owner')
                    ->whereIn('id', MeetupGroupMember::query()->where('user_id', $user->id)
                        ->where('status', MeetupGroupMember::STATUS_ACTIVE)->pluck('group_id'))
                    ->orderByDesc('members_count')->limit(8)->get(),
                $user,
            ),
            'my_next' => $user === null ? [] : $this->payload->events(
                MeetupEvent::query()->with(['group', 'organizer'])->published()->upcoming()
                    ->whereIn('id', MeetupEventResponse::query()->where('user_id', $user->id)
                        ->whereIn('status', [MeetupEventResponse::STATUS_GOING, MeetupEventResponse::STATUS_WAITLIST])
                        ->pluck('event_id'))
                    ->orderBy('starts_at')->limit(5)->get(),
                $user,
            ),
        ]);
    }

    public function events(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category' => ['nullable', 'string', MeetupCategories::rule().',all'],
            'q' => ['nullable', 'string', 'max:120'],
            'city' => ['nullable', 'string', 'max:120'],
            'mode' => ['nullable', 'in:all,'.implode(',', MeetupEvent::MODES)],
            'group_id' => ['nullable', 'integer'],
            'range' => ['nullable', 'in:upcoming,past,saved,going'],
            'sort' => ['nullable', 'in:soonest,distance,popularity,newest'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
            'radius_km' => ['nullable', 'numeric', 'min:1', 'max:500'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $user = $request->user();
        $place = $this->locations->resolve($request);

        $events = $this->discovery->events([
            'category' => $validated['category'] ?? null,
            'query' => $validated['q'] ?? null,
            'city' => $validated['city'] ?? $place->city,
            'mode' => $validated['mode'] ?? null,
            'group_id' => isset($validated['group_id']) ? (int) $validated['group_id'] : null,
            'range' => $validated['range'] ?? 'upcoming',
            'sort' => $validated['sort'] ?? null,
            'latitude' => $validated['lat'] ?? $place->latitude,
            'longitude' => $validated['lng'] ?? $place->longitude,
            'radius_km' => isset($validated['radius_km'])
                ? (float) $validated['radius_km']
                : (float) config('atutu.meetup.discover_radius_km', 30),
            'limit' => (int) ($validated['limit'] ?? 40),
            'user' => $user,
        ]);

        return response()->json([
            'events' => $this->payload->events($events, $user),
            'total' => $events->count(),
        ]);
    }

    public function groups(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category' => ['nullable', 'string', MeetupCategories::rule().',all'],
            'q' => ['nullable', 'string', 'max:120'],
            'city' => ['nullable', 'string', 'max:120'],
            'mine' => ['nullable', 'boolean'],
            'sort' => ['nullable', 'in:members,distance,newest,events'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
            'radius_km' => ['nullable', 'numeric', 'min:1', 'max:500'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $user = $request->user();
        $place = $this->locations->resolve($request);

        $groups = $this->discovery->groups([
            'category' => $validated['category'] ?? null,
            'query' => $validated['q'] ?? null,
            'city' => $validated['city'] ?? $place->city,
            'member_of' => filter_var($validated['mine'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'sort' => $validated['sort'] ?? 'members',
            'latitude' => $validated['lat'] ?? $place->latitude,
            'longitude' => $validated['lng'] ?? $place->longitude,
            'radius_km' => isset($validated['radius_km']) ? (float) $validated['radius_km'] : 40,
            'limit' => (int) ($validated['limit'] ?? 40),
        ], $user);

        return response()->json([
            'groups' => $this->payload->groups($groups, $user),
            'total' => $groups->count(),
        ]);
    }

    /**
     * The map: points, not pages. Distances come back so the marker label can say
     * "1.2 km" without a second round trip.
     */
    public function places(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
            'radius_km' => ['nullable', 'numeric', 'min:1', 'max:200'],
            'category' => ['nullable', 'string', MeetupCategories::rule().',all'],
            'q' => ['nullable', 'string', 'max:120'],
        ]);

        $place = $this->locations->resolve($request);

        return response()->json($this->discovery->places([
            'latitude' => $validated['lat'] ?? $place->latitude,
            'longitude' => $validated['lng'] ?? $place->longitude,
            'radius_km' => isset($validated['radius_km']) ? (float) $validated['radius_km'] : null,
            'category' => $validated['category'] ?? null,
            'query' => $validated['q'] ?? null,
        ]));
    }

    /**
     * Categories with how much is actually in them, so an empty bucket is not offered.
     */
    public function categories(): JsonResponse
    {
        $events = MeetupEvent::query()->published()->upcoming()
            ->selectRaw('category, COUNT(*) as total')->groupBy('category')->pluck('total', 'category');

        $groups = MeetupGroup::query()->listable()
            ->selectRaw('category, COUNT(*) as total')->groupBy('category')->pluck('total', 'category');

        $payload = array_map(function (array $row) use ($events, $groups): array {
            $row['events'] = (int) ($events[$row['key']] ?? 0);
            $row['groups'] = (int) ($groups[$row['key']] ?? 0);

            return $row;
        }, MeetupCategories::payload());

        return response()->json(['categories' => $payload]);
    }
}
