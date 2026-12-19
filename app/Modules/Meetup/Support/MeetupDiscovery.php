<?php

namespace App\Modules\Meetup\Support;

use App\Modules\Meetup\Models\MeetupEvent;
use App\Modules\Meetup\Models\MeetupEventResponse;
use App\Modules\Meetup\Models\MeetupGroup;
use App\Modules\Meetup\Models\MeetupGroupMember;
use App\Modules\Shared\Support\GeoService;
use App\Modules\Shared\Support\SearchText;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Finding things: what is happening near me, who is meeting about this interest.
 *
 * Distance is a two-stage filter, the same way Nearby does it — a cheap bounding box in
 * SQL narrows the candidate set, then the haversine runs in PHP on those rows only. A
 * radius predicate written as SQL trigonometry would scan every event in the country.
 */
final class MeetupDiscovery
{
    /**
     * Rows a single map or feed read will ever score, so a member in a dense area gets a
     * fast answer instead of a full table walk.
     */
    private const CANDIDATE_CAP = 500;

    public function __construct(private readonly GeoService $geo) {}

    /**
     * @param  array{category?: string|null, query?: string|null, city?: string|null, latitude?: float|null, longitude?: float|null, radius_km?: float|null, mode?: string|null, group_id?: int|null, range?: string, sort?: string, limit?: int, user?: User|null}  $filters
     * @return Collection<int, MeetupEvent>
     */
    public function events(array $filters): Collection
    {
        $range = $filters['range'] ?? 'upcoming';
        $user = $filters['user'] ?? null;

        $query = MeetupEvent::query()->with(['group', 'organizer']);

        if ($range === 'saved' || $range === 'going') {
            if ($user === null) {
                return collect();
            }

            $query->whereIn('id', $this->respondedEvents($user, $range));
        } else {
            $query->published();

            if ($range === 'past') {
                $query->where('starts_at', '<', now());
            } else {
                $query->upcoming();
            }
        }

        $this->applyEventFacets($query, $filters);

        $sort = $filters['sort'] ?? ($this->hasCentre($filters) && $range !== 'saved' && $range !== 'going' ? 'distance' : 'soonest');

        if ($sort !== 'distance') {
            $this->orderEvents($query, $sort);

            return $query->limit((int) ($filters['limit'] ?? 40))->get();
        }

        return $this->byDistance($query, $filters, (int) ($filters['limit'] ?? 40));
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyEventFacets(Builder $query, array $filters): void
    {
        if (($filters['category'] ?? null) !== null && $filters['category'] !== 'all') {
            $query->where(fn (Builder $inner) => $inner
                ->where('meetup_events.category', $filters['category'])
                ->orWhereHas('group', fn (Builder $group) => $group->where('category', $filters['category'])));
        }

        if (! empty($filters['group_id'])) {
            $query->where('group_id', (int) $filters['group_id']);
        }

        if (! empty($filters['mode']) && $filters['mode'] !== 'all') {
            $query->where('mode', $filters['mode']);
        }

        if (! empty($filters['city'])) {
            $query->where('city', 'like', trim((string) $filters['city']));
        }

        if (! empty($filters['query'])) {
            $likes = SearchText::likes(trim((string) $filters['query']));

            $query->where(function (Builder $inner) use ($likes): void {
                foreach ($likes as $like) {
                    $inner->orWhere('meetup_events.title', 'like', $like)
                        ->orWhere('meetup_events.title_myanmar', 'like', $like)
                        ->orWhere('meetup_events.description', 'like', $like)
                        ->orWhere('meetup_events.venue_name', 'like', $like)
                        ->orWhere('meetup_events.city', 'like', $like)
                        ->orWhereHas('group', fn (Builder $group) => $group
                            ->where('name', 'like', $like)
                            ->orWhere('name_myanmar', 'like', $like));
                }
            });
        }
    }

    private function orderEvents(Builder $query, string $sort): void
    {
        match ($sort) {
            'popularity' => $query->orderByDesc('attendees_count')->orderBy('starts_at'),
            'newest' => $query->latest('id'),
            default => $query->orderBy('starts_at'),
        };
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, MeetupEvent>
     */
    private function byDistance(Builder $query, array $filters, int $limit): Collection
    {
        $lat = (float) $filters['latitude'];
        $lng = (float) $filters['longitude'];
        $radius = (float) ($filters['radius_km'] ?? 30);
        $box = $this->geo->boundingBox($lat, $lng, $radius);

        $rows = $query
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->whereBetween('latitude', [$box['min_lat'], $box['max_lat']])
            ->whereBetween('longitude', [$box['min_lng'], $box['max_lng']])
            ->limit(self::CANDIDATE_CAP)
            ->get();

        return $rows
            ->map(function (MeetupEvent $event) use ($lat, $lng): MeetupEvent {
                $event->distance_km = round($this->geo->distanceKm($lat, $lng, (float) $event->latitude, (float) $event->longitude), 1);

                return $event;
            })
            ->filter(fn (MeetupEvent $event): bool => $event->distance_km <= $radius)
            ->sortBy('distance_km')
            ->take($limit)
            ->values();
    }

    /**
     * Places to drop on a map: events and groups with coordinates, nearest first.
     *
     * @param  array{latitude?: float|null, longitude?: float|null, radius_km?: float|null, category?: string|null, query?: string|null}  $filters
     * @return array{centre: array{lat: float, lng: float}|null, radius_km: float|null, events: list<array<string, mixed>>, groups: list<array<string, mixed>>, truncated: bool}
     */
    public function places(array $filters): array
    {
        $hasCentre = $this->hasCentre($filters);
        $radius = (float) ($filters['radius_km'] ?? ($hasCentre ? 25 : 0));

        $events = $hasCentre
            ? $this->bounded(MeetupEvent::query()->published()->upcoming(), $filters, $radius, 'meetup_events')
                ->with('group:id,name,slug,theme_color')->limit(self::CANDIDATE_CAP)->get()
            : MeetupEvent::query()->published()->upcoming()
                ->whereNotNull('latitude')->whereNotNull('longitude')
                ->when(($filters['category'] ?? null) && $filters['category'] !== 'all', fn (Builder $q) => $q->where('category', $filters['category']))
                ->orderBy('starts_at')->limit(200)->get();

        $groups = $hasCentre
            ? $this->bounded(MeetupGroup::query()->listable(), $filters, $radius, 'meetup_groups')
                ->limit(self::CANDIDATE_CAP)->get()
            : MeetupGroup::query()->listable()->whereNotNull('latitude')->whereNotNull('longitude')
                ->when(($filters['category'] ?? null) && $filters['category'] !== 'all', fn (Builder $q) => $q->where('category', $filters['category']))
                ->orderByDesc('members_count')->limit(120)->get();

        return [
            'centre' => $hasCentre ? ['lat' => (float) $filters['latitude'], 'lng' => (float) $filters['longitude']] : null,
            'radius_km' => $hasCentre ? $radius : null,
            'events' => $events->map(fn (MeetupEvent $event): array => [
                'id' => $event->id,
                'title' => $event->title,
                'starts_at' => $event->starts_at?->toIso8601String(),
                'mode' => $event->mode,
                'city' => $event->city,
                'category' => $event->category ?? $event->group?->category,
                'latitude' => (float) $event->latitude,
                'longitude' => (float) $event->longitude,
                'attendees_count' => (int) $event->attendees_count,
                'group_name' => $event->group?->name,
            ])->values()->all(),
            'groups' => $groups->map(fn (MeetupGroup $group): array => [
                'id' => $group->id,
                'slug' => $group->slug,
                'name' => $group->name,
                'category' => $group->category,
                'city' => $group->city,
                'members_count' => (int) $group->members_count,
                'latitude' => (float) $group->latitude,
                'longitude' => (float) $group->longitude,
            ])->values()->all(),
            'truncated' => $events->count() >= self::CANDIDATE_CAP || $groups->count() >= self::CANDIDATE_CAP,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function bounded(Builder $query, array $filters, float $radius, string $table): Builder
    {
        $box = $this->geo->boundingBox((float) $filters['latitude'], (float) $filters['longitude'], $radius);

        $query->whereNotNull($table.'.latitude')
            ->whereNotNull($table.'.longitude')
            ->whereBetween($table.'.latitude', [$box['min_lat'], $box['max_lat']])
            ->whereBetween($table.'.longitude', [$box['min_lng'], $box['max_lng']]);

        if (! empty($filters['query'])) {
            $likes = SearchText::likes(trim((string) $filters['query']));
            $column = $table === 'meetup_events' ? ['title', 'title_myanmar'] : ['name', 'name_myanmar'];

            $query->where(fn (Builder $inner) => collect($likes)->each(
                fn (string $like) => $inner->orWhere($column[0], 'like', $like)->orWhere($column[1], 'like', $like),
            ));
        }

        return $query;
    }

    /**
     * @param  array{category?: string|null, query?: string|null, city?: string|null, latitude?: float|null, longitude?: float|null, radius_km?: float|null, sort?: string, limit?: int, member_of?: bool}  $filters
     * @return Collection<int, MeetupGroup>
     */
    public function groups(array $filters, ?User $user = null): Collection
    {
        $query = MeetupGroup::query()->with('owner');

        if (! empty($filters['member_of']) && $user !== null) {
            $query->whereIn('id', MeetupGroupMember::query()
                ->where('user_id', $user->id)
                ->where('status', MeetupGroupMember::STATUS_ACTIVE)
                ->pluck('group_id'));
        } else {
            $query->listable();
        }

        if (($filters['category'] ?? null) !== null && $filters['category'] !== 'all') {
            $query->inCategory($filters['category']);
        }

        if (! empty($filters['city'])) {
            $query->where('city', 'like', trim((string) $filters['city']));
        }

        if (! empty($filters['query'])) {
            $likes = SearchText::likes(trim((string) $filters['query']));

            $query->where(fn (Builder $inner) => collect($likes)->each(
                fn (string $like) => $inner->orWhere('name', 'like', $like)->orWhere('name_myanmar', 'like', $like)->orWhere('about', 'like', $like),
            ));
        }

        $sort = $filters['sort'] ?? 'members';

        if ($sort === 'distance' && $this->hasCentre($filters)) {
            $rows = $this->bounded($query, $filters, (float) ($filters['radius_km'] ?? 40), 'meetup_groups')->get();

            return $rows
                ->map(function (MeetupGroup $group) use ($filters): MeetupGroup {
                    $centre = $this->centre($filters);
                    $group->distance_km = round($this->geo->distanceKm(
                        $centre['lat'], $centre['lng'],
                        (float) $group->latitude, (float) $group->longitude,
                    ), 1);

                    return $group;
                })
                ->sortBy('distance_km')
                ->take((int) ($filters['limit'] ?? 40))
                ->values();
        }

        match ($sort) {
            'newest' => $query->latest('id'),
            'events' => $query->orderByDesc('events_count'),
            default => $query->orderByDesc('members_count'),
        };

        return $query->limit((int) ($filters['limit'] ?? 40))->get();
    }

    /**
     * The interests this member actually acts on, so the feed leads with them and the
     * launcher can say "because you joined 3 running groups".
     *
     * @return list<string>
     */
    public function interests(?User $user): array
    {
        if ($user === null) {
            return [];
        }

        return MeetupGroupMember::query()
            ->where('meetup_group_members.user_id', $user->id)
            ->where('meetup_group_members.status', MeetupGroupMember::STATUS_ACTIVE)
            ->join('meetup_groups', 'meetup_groups.id', '=', 'meetup_group_members.group_id')
            ->select('meetup_groups.category', DB::raw('COUNT(*) as weight'))
            ->groupBy('meetup_groups.category')
            ->orderByDesc('weight')
            ->pluck('category')
            ->filter(fn (?string $key): bool => MeetupCategories::has($key))
            ->take(5)
            ->values()
            ->all();
    }

    /**
     * @return list<int>
     */
    private function respondedEvents(User $user, string $range): array
    {
        $query = MeetupEventResponse::query()->where('user_id', $user->id);

        $ids = $range === 'saved'
            ? $query->where('is_saved', true)->pluck('event_id')
            : $query->where('status', MeetupEventResponse::STATUS_GOING)->pluck('event_id');

        return $ids->all();
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function hasCentre(array $filters): bool
    {
        return isset($filters['latitude'], $filters['longitude'])
            && is_numeric($filters['latitude']) && is_numeric($filters['longitude']);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{lat: float, lng: float}
     */
    private function centre(array $filters): array
    {
        return ['lat' => (float) $filters['latitude'], 'lng' => (float) $filters['longitude']];
    }
}
