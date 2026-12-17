<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Publishers;

use App\Modules\Harvest\Contracts\ContentPublisher;
use App\Modules\Harvest\Models\HarvestItem;
use App\Modules\Harvest\Publishers\Concerns\MapsPayload;
use App\Modules\Harvest\Support\HarvestSlugs;
use App\Modules\Harvest\Support\HarvestTargets;
use App\Modules\Harvest\Support\PublishResult;
use App\Modules\Live\Models\LiveMatch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/*
 * Writing an approved fixture.
 *
 * `score_a`, `score_b` and `result_note` are never in the whitelist. A feed that is
 * ten minutes behind is a wrong result on a member's screen, and Atutu states
 * results rather than repeating somebody else's — the same reason `is_featured`
 * and `booking_event_id` stay with the operator who reads the hub.
 *
 * A fixture with no feed goes out as a draft. The schedule page would otherwise
 * advertise something to watch with nothing to point at, and the admin who typed
 * the broadcaster's address is the one who decides when it is public.
 */
final class LiveMatchPublisher implements ContentPublisher
{
    use MapsPayload;

    private const FIELDS = [
        'title',
        'title_myanmar',
        'sport',
        'competition',
        'stage',
        'contestant_a',
        'contestant_b',
        'venue',
        'city',
        'timezone',
        'starts_at',
        'ends_at',
        'feed_url',
        'feed_kind',
        'broadcaster_name',
        'cover_image_url',
        'access',
    ];

    public function target(): string
    {
        return HarvestTargets::LIVE;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function findExisting(string $externalId, array $payload): ?Model
    {
        $title = $this->string($payload, 'title', 200);
        $slug = $title === null ? null : Str::slug($title);

        if ($slug === null) {
            return null;
        }

        $match = LiveMatch::query()->where('slug', $slug)->first();

        if ($match !== null) {
            return $match;
        }

        $starts = $this->start($payload);
        $home = $this->string($payload, 'contestant_a', 160);
        $away = $this->string($payload, 'contestant_b', 160);

        // A feed that renames "Yangon United" to "Yangon Utd" is the same fixture;
        // kickoff and the two names are what say so.
        if ($starts === null || $home === null || $away === null) {
            return null;
        }

        return LiveMatch::query()
            ->whereDate('starts_at', $starts->toDateString())
            ->whereRaw('lower(contestant_a) = ?', [mb_strtolower($home)])
            ->whereRaw('lower(contestant_b) = ?', [mb_strtolower($away)])
            ->first();
    }

    public function publish(HarvestItem $item): PublishResult
    {
        $payload = (array) $item->payload;
        $fields = $this->only($payload, self::FIELDS);

        if (($fields['title'] ?? '') === '' || ($fields['starts_at'] ?? '') === '') {
            throw new \RuntimeException('A fixture needs a title and a kickoff time.');
        }

        $fields['title'] = $this->clip($fields['title'], 200);

        // A feed address the source did not classify cannot be played, so it is
        // left off rather than published as one of the four kinds by assumption.
        if (! empty($fields['feed_url']) && empty($fields['feed_kind'])) {
            unset($fields['feed_url']);
        }

        $fields['feed_url'] = $this->clip($fields['feed_url'] ?? null, 500);

        $starts = Carbon::parse($fields['starts_at']);
        $end = isset($fields['ends_at']) ? Carbon::parse($fields['ends_at']) : $starts->copy()->addHours(2);
        $hasFeed = filled($fields['feed_url'] ?? null) && in_array($fields['feed_kind'] ?? null, LiveMatch::FEED_KINDS, true);

        $fields['status'] = match (true) {
            ! $hasFeed => LiveMatch::STATUS_DRAFT,
            $end->lt(now()) => LiveMatch::STATUS_ARCHIVED,
            default => LiveMatch::STATUS_PUBLISHED,
        };

        if (! $hasFeed) {
            unset($fields['access']);
        }

        $fields = array_filter($fields, static fn (mixed $value): bool => $value !== null && $value !== '');

        $existing = $this->findExisting((string) $item->external_id, $payload);

        if ($existing instanceof LiveMatch) {
            $existing->fill($fields)->save();

            return PublishResult::updated(
                $existing,
                'Updated '.$existing->title.' ('.$existing->starts_at->format('M j, H:i').'); the result was left for the hub to state.'
            );
        }

        $match = LiveMatch::create($fields + [
            'slug' => HarvestSlugs::unique((string) $fields['title'], LiveMatch::class, limit: 180),
        ]);

        return PublishResult::created(
            $match,
            $hasFeed
                ? 'Published '.$match->title.' on '.$match->starts_at->format('M j').', '.$match->starts_at->format('H:i').'.'
                : 'Stored '.$match->title.' as a draft — no feed to point at yet.',
        );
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
