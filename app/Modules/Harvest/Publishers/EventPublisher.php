<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Publishers;

use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Harvest\Contracts\ContentPublisher;
use App\Modules\Harvest\Models\HarvestItem;
use App\Modules\Harvest\Publishers\Concerns\MapsPayload;
use App\Modules\Harvest\Support\HarvestSlugs;
use App\Modules\Harvest\Support\HarvestTargets;
use App\Modules\Harvest\Support\PublishResult;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/*
 * Writing an approved event.
 *
 * `organizer_user_id`, `is_featured` and the settlement columns stay out: a
 * harvested listing is not somebody's account, and money is not the internet's to
 * claim. Sales dates are not invented either — ticket types are what make an event
 * sellable, and those are typed by hand.
 *
 * The only thing added to the text is the link the claim came from. `booking_events`
 * has no provenance column, and an event page that says where the date came from is
 * a page a member can check for themselves.
 */
final class EventPublisher implements ContentPublisher
{
    use MapsPayload;

    private const FIELDS = [
        'title',
        'category',
        'cover_image_url',
        'venue_name',
        'address',
        'city',
        'latitude',
        'longitude',
        'timezone',
        'starts_at',
        'ends_at',
        'doors_open_at',
        'organizer_name',
        'age_limit',
    ];

    public function target(): string
    {
        return HarvestTargets::EVENT;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function findExisting(string $externalId, array $payload): ?Model
    {
        $title = $this->string($payload, 'title', 160);
        $starts = $this->start($payload);

        if ($title === null) {
            return null;
        }

        return BookingEvent::query()
            ->where('slug', Str::slug($title))
            ->when($starts !== null, static fn ($query) => $query->whereDate('starts_at', $starts->toDateString()))
            ->first()
            ?? ($starts === null ? null : BookingEvent::query()
                ->where('title', $title)
                ->whereDate('starts_at', $starts->toDateString())
                ->first());
    }

    public function publish(HarvestItem $item): PublishResult
    {
        $payload = (array) $item->payload;
        $fields = $this->only($payload, self::FIELDS);

        foreach (['title', 'venue_name', 'city', 'organizer_name', 'starts_at'] as $required) {
            if (($fields[$required] ?? '') === '') {
                throw new \RuntimeException("An event needs a {$required} before it can be published.");
            }
        }

        $fields['title'] = $this->clip($fields['title'], 160);
        $fields['venue_name'] = $this->clip($fields['venue_name'], 160);
        $fields['city'] = $this->clip($fields['city'], 120);
        $fields['organizer_name'] = $this->clip($fields['organizer_name'], 160);
        $fields = array_filter($fields, static fn (mixed $value): bool => $value !== null && $value !== '');

        $starts = Carbon::parse($fields['starts_at']);
        $end = isset($fields['ends_at']) ? Carbon::parse($fields['ends_at']) : $starts;
        $fields['status'] = $end->lt(now()) ? BookingEvent::STATUS_ENDED : BookingEvent::STATUS_PUBLISHED;

        $existing = $this->findExisting((string) $item->external_id, $payload);

        if ($existing instanceof BookingEvent) {
            $written = $this->description($item, $payload, $existing->description);

            if ($written !== null) {
                $fields['description'] = $written;
            }

            $existing->fill($fields)->save();

            return PublishResult::updated(
                $existing,
                'Refreshed '.$existing->title.'; ticket prices and the organiser account were left alone.',
            );
        }

        $fields['description'] = $this->description($item, $payload);
        $fields['cover_image_url'] = $this->clip($payload['cover_image_url'] ?? null, 500);

        $event = BookingEvent::create(array_filter($fields, static fn (mixed $value): bool => $value !== null && $value !== '') + [
            'slug' => HarvestSlugs::unique((string) $fields['title'], BookingEvent::class, limit: 160),
        ]);

        return PublishResult::created(
            $event,
            'New event listing for '.$event->starts_at->format('M j').': '.$event->title.' at '.$event->venue_name.'.',
        );
    }

    /**
     * A description the source wrote, with the page it came from underneath. An
     * existing hand-written paragraph is only replaced when the harvest brings one
     * too: the organiser's own words beat a listing site's copy of them, and a bare
     * source line is not worth deleting a paragraph for.
     *
     * @param  array<string, mixed>  $payload
     */
    private function description(HarvestItem $item, array $payload, ?string $current = null): ?string
    {
        $text = $this->clip($payload['description'] ?? null, 4000);
        $url = $this->clip($item->source_url, 500);

        if ($text === null && ($url === null || trim((string) $current) !== '')) {
            return null;
        }

        $paragraph = $text ?? (string) $current;

        return $url === null ? $paragraph : trim($paragraph."\n\nListing: ".Str::limit($url, 300, ''));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function start(array $payload): ?Carbon
    {
        $value = $payload['starts_at'] ?? null;

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
