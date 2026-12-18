<?php

namespace App\Modules\Expo\Support;

use App\Modules\Expo\Models\ExpoAnnouncement;
use App\Modules\Expo\Models\ExpoBooth;
use App\Modules\Expo\Models\ExpoEvent;
use App\Modules\Expo\Models\ExpoExhibitor;
use App\Modules\Expo\Models\ExpoHall;
use App\Modules\Expo\Models\ExpoSession;
use App\Modules\Expo\Models\ExpoVisit;
use App\Modules\Shared\Support\SearchText;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The one read path every expo surface shares: the visitor page, the mini app and the
 * organiser desk all ask for the same payload, so the shape is decided once here.
 *
 * It is deliberately a whole fair rather than a page of it. A visitor inside a hall has
 * two bars of signal at best, so the floor plan, the directory and the programme are
 * handed over together and every filter after that is a client-side one.
 */
class ExpoCatalog
{
    /**
     * @return array<string, mixed>
     */
    public function payload(ExpoEvent $event): array
    {
        $halls = $this->halls($event);
        $exhibitors = $this->exhibitors($event);
        $booths = $this->booths($event);
        $sessions = $this->sessions($event);
        $announcements = $this->announcements($event);
        $byId = $exhibitors->keyBy('id');

        return [
            'event' => $this->event($event),
            'halls' => $halls
                ->map(fn (ExpoHall $hall): array => [
                    'id' => $hall->id,
                    'code' => $hall->code,
                    'name' => $hall->name,
                    'name_myanmar' => $hall->name_myanmar,
                    'description' => $hall->description,
                    'map_image_url' => $this->media($hall->map_image_url),
                    'map_width' => $hall->map_width,
                    'map_height' => $hall->map_height,
                    'color' => $hall->color ?: $event->theme_color,
                    'booths' => $booths
                        ->where('expo_hall_id', $hall->id)
                        ->map(fn (ExpoBooth $booth): array => $this->pin($booth, $byId))
                        ->values()
                        ->all(),
                ])
                ->values()
                ->all(),
            'exhibitors' => $exhibitors
                ->map(fn (ExpoExhibitor $exhibitor): array => $this->exhibitor($exhibitor, $booths))
                ->values()
                ->all(),
            'sessions' => $sessions,
            'announcements' => $announcements,
            'filters' => [
                'sectors' => $exhibitors
                    ->pluck('sector')
                    ->filter()
                    ->unique()
                    ->sort()
                    ->values()
                    ->all(),
                'countries' => $exhibitors
                    ->groupBy('country_code')
                    ->map(fn (Collection $group): array => [
                        'code' => (string) $group->first()->country_code,
                        'name' => (string) $group->first()->country,
                        'count' => $group->count(),
                    ])
                    ->sortByDesc('count')
                    ->values()
                    ->all(),
            ],
            'stats' => $this->stats($event, $halls, $booths, $exhibitors, $sessions, $announcements),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function event(ExpoEvent $event): array
    {
        return [
            'id' => $event->id,
            'slug' => $event->slug,
            'name' => $event->name,
            'name_myanmar' => $event->name_myanmar,
            'tagline' => $event->tagline,
            'description' => $event->description,
            'organizer_name' => $event->organizer_name,
            'venue_name' => $event->venue_name,
            'venue_address' => $event->venue_address,
            'city' => $event->city,
            'latitude' => $event->latitude,
            'longitude' => $event->longitude,
            'starts_at' => $this->at($event, $event->starts_at),
            'ends_at' => $this->at($event, $event->ends_at),
            'daily_open_time' => $event->daily_open_time,
            'daily_close_time' => $event->daily_close_time,
            'timezone' => $event->venueTimezone(),
            'local_date' => $event->localNow()->toDateString(),
            'local_time' => $event->localNow()->format('H:i'),
            'expected_visitors' => $event->expected_visitors,
            'ticket_event_id' => $event->ticket_event_id,
            'hero_image_url' => $this->media($event->hero_image_url),
            'theme_color' => $event->theme_color,
            'entry_note' => $event->entry_note,
            'contact_phone' => $event->contact_phone,
            'website' => $event->website,
            'highlights' => (array) ($event->highlights ?? []),
            'facilities' => (array) ($event->facilities ?? []),
            'travel' => (array) ($event->travel ?? []),
            'faq' => (array) ($event->faq ?? []),
            'status' => $event->status,
            'is_open_now' => $event->isOpenNow(),
            'day_number' => $event->dayNumber(),
            'day_count' => $event->dayCount(),
            'doors_label' => $event->doorsLabel(),
            'doors_label_myanmar' => $event->doorsLabelMy(),
        ];
    }

    private function halls(ExpoEvent $event): Collection
    {
        return $event->halls()->active()->get();
    }

    private function exhibitors(ExpoEvent $event): Collection
    {
        return $event->exhibitors()->published()->orderBy('name')->get();
    }

    /**
     * Booths carry their exhibitor id, and the directory is already loaded, so the pins
     * are joined in memory rather than through a relation that would refetch the
     * directory once per hall.
     */
    private function booths(ExpoEvent $event): Collection
    {
        return $event->booths()
            ->active()
            ->orderBy('expo_hall_id')
            ->orderBy('code')
            ->get();
    }

    /**
     * @return array<string, mixed>
     */
    private function pin(ExpoBooth $booth, Collection $byId): array
    {
        $exhibitor = $byId->get($booth->expo_exhibitor_id);

        return [
            'id' => $booth->id,
            'hall_id' => $booth->expo_hall_id,
            'code' => $booth->code,
            'label' => $booth->label ?: $exhibitor?->name,
            'kind' => $booth->kind,
            'status' => $booth->status,
            'zone' => $booth->zone,
            'size_sqm' => $booth->size_sqm === null ? null : (float) $booth->size_sqm,
            'x' => $booth->pos_x,
            'y' => $booth->pos_y,
            'w' => $booth->pos_w,
            'h' => $booth->pos_h,
            'exhibitor_id' => $exhibitor?->id,
            'exhibitor_name' => $exhibitor?->name,
            'sector' => $exhibitor?->sector,
            'country_code' => $exhibitor?->country_code,
            'featured' => (bool) ($exhibitor?->is_featured ?? false),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function exhibitor(ExpoExhibitor $exhibitor, Collection $booths): array
    {
        $stands = $booths->where('expo_exhibitor_id', $exhibitor->id);

        return [
            'id' => $exhibitor->id,
            'code' => $exhibitor->code,
            'name' => $exhibitor->name,
            'name_myanmar' => $exhibitor->name_myanmar,
            'country' => $exhibitor->country,
            'country_code' => $exhibitor->country_code,
            'region' => $exhibitor->region,
            'sector' => $exhibitor->sector,
            'sectors' => array_values((array) ($exhibitor->sectors ?? [])),
            'summary' => $exhibitor->summary,
            'description' => $exhibitor->description,
            'products' => array_values((array) ($exhibitor->products ?? [])),
            'logo_url' => $this->media($exhibitor->logo_url),
            'contact_name' => $exhibitor->contact_name,
            'contact_phone' => $exhibitor->contact_phone,
            'website' => $exhibitor->website,
            'facebook' => $exhibitor->facebook,
            'verified' => (bool) $exhibitor->is_verified,
            'featured' => (bool) $exhibitor->is_featured,
            'booths' => $stands
                ->map(fn (ExpoBooth $booth): array => [
                    'id' => $booth->id,
                    'code' => $booth->code,
                    'hall_id' => $booth->expo_hall_id,
                    'kind' => $booth->kind,
                    'size_sqm' => $booth->size_sqm === null ? null : (float) $booth->size_sqm,
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sessions(ExpoEvent $event): array
    {
        return $event->sessions()
            ->published()
            ->orderBy('starts_at')
            ->get()
            ->map(fn (ExpoSession $session): array => [
                'id' => $session->id,
                'title' => $session->title,
                'title_myanmar' => $session->title_myanmar,
                'description' => $session->description,
                'kind' => $session->kind,
                'starts_at' => $this->at($event, $session->starts_at),
                'ends_at' => $this->at($event, $session->ends_at),
                'day' => $session->starts_at?->toDateString(),
                'speaker' => $session->speaker,
                'speaker_org' => $session->speaker_org,
                'language' => $session->language,
                'interpretation' => array_values((array) ($session->interpretation ?? [])),
                'hall_id' => $session->expo_hall_id,
                'room' => $session->room,
                'capacity' => $session->capacity,
                'registration_required' => (bool) $session->registration_required,
                'live' => $session->isLive(),
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function announcements(ExpoEvent $event): array
    {
        return $event->announcements()
            ->visible()
            ->ordered()
            ->limit(30)
            ->get()
            ->map(fn (ExpoAnnouncement $note): array => [
                'id' => $note->id,
                'title' => $note->title,
                'title_myanmar' => $note->title_myanmar,
                'body' => $note->body,
                'body_myanmar' => $note->body_myanmar,
                'kind' => $note->kind,
                'pinned' => (bool) $note->is_pinned,
                'urgent' => (bool) $note->is_urgent,
                'published_at' => $this->at($event, $note->published_at),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  list<array<string, mixed>>  $sessions
     * @param  list<array<string, mixed>>  $announcements
     * @return array<string, mixed>
     */
    private function stats(
        ExpoEvent $event,
        Collection $halls,
        Collection $booths,
        Collection $exhibitors,
        array $sessions,
        array $announcements,
    ): array {
        $today = $event->localNow()->toDateString();

        return [
            'halls' => $halls->count(),
            'booths' => $booths->count(),
            'booths_occupied' => $booths->where('status', ExpoBooth::STATUS_OCCUPIED)->count(),
            'booths_available' => $booths->where('status', ExpoBooth::STATUS_AVAILABLE)->count(),
            'exhibitors' => $exhibitors->count(),
            'foreign_exhibitors' => $exhibitors->filter->isForeign()->count(),
            'countries' => $exhibitors->pluck('country_code')->filter()->unique()->count(),
            'sessions' => count($sessions),
            'sessions_today' => collect($sessions)
                ->where('day', $today)
                ->count(),
            'announcements' => count($announcements),
            'visitors_today' => $this->visitorsOn($event, $today),
        ];
    }

    /**
     * Distinct visitor tokens, not page hits — an organiser reading "visitors today"
     * wants people through the door, and one visitor tapping ten booths would otherwise
     * report a crowd that is not there.
     */
    public function visitorsOn(ExpoEvent $event, string $date): int
    {
        return (int) ExpoVisit::query()
            ->where('expo_event_id', $event->id)
            ->onDate($date)
            ->whereNotNull('visitor_token')
            ->distinct()
            ->count('visitor_token');
    }

    /**
     * A search over the whole fair in one request, matching Myanmar terms in whichever
     * encoding the visitor typed.
     *
     * @return list<array<string, mixed>>
     */
    public function search(ExpoEvent $event, string $term, int $limit = 20): array
    {
        $term = trim($term);

        if ($term === '') {
            return [];
        }

        $rows = [];

        foreach (SearchText::likes($term) as $pattern) {
            ExpoExhibitor::query()
                ->where('expo_event_id', $event->id)
                ->published()
                ->where(fn ($query) => $query
                    ->where('name', 'like', $pattern)
                    ->orWhere('name_myanmar', 'like', $pattern)
                    ->orWhere('summary', 'like', $pattern)
                    ->orWhere('region', 'like', $pattern))
                ->limit($limit)
                ->get()
                ->each(function (ExpoExhibitor $exhibitor) use (&$rows, $event): void {
                    $rows[$exhibitor->id] = [
                        'kind' => 'exhibitor',
                        'id' => $exhibitor->id,
                        'title' => $exhibitor->name,
                        'subtitle' => trim(Str::headline((string) $exhibitor->sector).' · '.(string) $exhibitor->country),
                        'detail' => $this->boothLabel($exhibitor, $event),
                    ];
                });
        }

        foreach (SearchText::likes($term) as $pattern) {
            ExpoSession::query()
                ->where('expo_event_id', $event->id)
                ->published()
                ->where(fn ($query) => $query
                    ->where('title', 'like', $pattern)
                    ->orWhere('title_myanmar', 'like', $pattern)
                    ->orWhere('speaker', 'like', $pattern))
                ->limit($limit)
                ->get()
                ->each(function (ExpoSession $session) use (&$rows): void {
                    $rows['s'.$session->id] = [
                        'kind' => 'session',
                        'id' => $session->id,
                        'title' => $session->title,
                        'subtitle' => $session->starts_at?->format('M j, H:i') ?? '',
                        'detail' => $session->speaker,
                    ];
                });
        }

        return array_slice(array_values($rows), 0, $limit);
    }

    private function boothLabel(ExpoExhibitor $exhibitor, ExpoEvent $event): string
    {
        $codes = ExpoBooth::query()
            ->where('expo_exhibitor_id', $exhibitor->id)
            ->where('expo_event_id', $event->id)
            ->pluck('code');

        return $codes->isEmpty() ? '' : $codes->implode(', ');
    }

    private function stamp(mixed $value): ?string
    {
        return $value === null ? null : Carbon::parse($value)->toIso8601String();
    }

    /**
     * A stamp from an expo table is a wall-clock time at the venue, so it is re-read in
     * the fair's own zone before it is handed out. Left as UTC, a phone set to Yangon time
     * would show a 10:00 talk as starting at 16:30.
     */
    private function at(ExpoEvent $event, mixed $value): ?string
    {
        return $value === null ? null : $event->wall($value)?->toIso8601String();
    }

    /**
     * A plan image stored on the local disk is relative to the app root, and this install
     * lives under /Atutu — a bare "/storage/..." src would 404 on the venue Wi-Fi and the
     * visitor would see an empty floor.
     */
    public static function media(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        return preg_match('~^(https?:)?//~', $path) === 1
            ? $path
            : rtrim((string) config('app.url'), '/').'/'.ltrim($path, '/');
    }
}
