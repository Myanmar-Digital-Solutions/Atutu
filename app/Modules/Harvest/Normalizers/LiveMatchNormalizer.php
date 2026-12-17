<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Normalizers;

use App\Modules\Harvest\Contracts\ContentNormalizer;
use App\Modules\Harvest\Models\HarvestSource;
use App\Modules\Harvest\Support\HarvestCategories;
use App\Modules\Harvest\Support\HarvestDates;
use App\Modules\Harvest\Support\HarvestDraft;
use App\Modules\Harvest\Support\HarvestReader;
use App\Modules\Live\Models\LiveMatch;
use Illuminate\Support\Carbon;

/*
 * A fixture list, not a broadcast.
 *
 * Atutu holds no rights to any match, so harvesting the live hub means the
 * schedule only: who plays whom, in which competition, at what time. The feed
 * address is typed by an operator when the platform has something to point at,
 * which is why a fixture with no feed still queues — as a draft the admin can
 * complete — instead of being thrown away.
 *
 * Two things never come from a feed. A score is not harvested: an API that has
 * not been updated yet is a wrong result on a member's screen, and the result is
 * something this app states. And a match whose kickoff is already behind us by
 * more than a day is history, not a listing, so it is dropped.
 */
final class LiveMatchNormalizer implements ContentNormalizer
{
    public function target(): string
    {
        return 'live';
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public function normalize(array $row, HarvestSource $source): ?HarvestDraft
    {
        $home = HarvestReader::text($row, ['contestant_a', 'home', 'home_team', 'team_a', 'local', 'first'], 160);
        $away = HarvestReader::text($row, ['contestant_b', 'away', 'away_team', 'team_b', 'visitor', 'second'], 160);
        $starts = HarvestDates::parse(
            HarvestReader::text($row, ['starts_at', 'kickoff', 'date', 'datetime', 'start_time', 'scheduled', 'match_date'], 80),
        );

        if ($home === null || $away === null || $starts === null) {
            return null;
        }

        if ($starts->lt(now()->subDay()) || $starts->gt(now()->addDays(max(1, (int) config('harvest.targets.live.max_days_ahead', 21))))) {
            return null;
        }

        $title = HarvestReader::text($row, ['title', 'name', 'match', 'event'], 160)
            ?? $home.' vs '.$away;
        $feed = HarvestReader::url($row, ['feed_url', 'stream_url', 'watch_url', 'live_url', 'broadcast_url']);
        $feedKind = $this->feedKind($feed);
        $ends = HarvestDates::parse(HarvestReader::text($row, ['ends_at', 'end_time', 'kickoff_end'], 60));

        $fields = array_filter([
            'title' => $title,
            'title_myanmar' => HarvestReader::text($row, ['title_myanmar', 'myanmar'], 200),
            'sport' => HarvestCategories::sport(implode(' ', array_filter([
                HarvestReader::text($row, ['sport', 'category', 'type', 'discipline'], 60),
                $title,
            ]))),
            'competition' => HarvestReader::text($row, ['competition', 'league', 'tournament', 'event_name'], 160),
            'stage' => HarvestReader::text($row, ['stage', 'round', 'week'], 120),
            'contestant_a' => $home,
            'contestant_b' => $away,
            'venue' => HarvestReader::text($row, ['venue', 'stadium', 'arena', 'location'], 180),
            'city' => HarvestReader::text($row, ['city', 'town', 'place'], 120),
            'timezone' => (string) config('atutu.mini_apps.timezone', 'Asia/Yangon'),
            'starts_at' => $starts->toDateTimeString(),
            'ends_at' => $ends?->gt($starts) ? $ends->toDateTimeString() : null,
            'feed_url' => $feedKind === null ? null : $feed,
            'feed_kind' => $feedKind,
            'broadcaster_name' => HarvestReader::text($row, ['broadcaster_name', 'broadcaster', 'channel', 'network'], 160),
            'cover_image_url' => HarvestReader::url($row, ['cover_image_url', 'image', 'image_url', 'thumb']),
            'access' => $feedKind === null ? null : $this->access($row),
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        $confidence = HarvestReader::completeness([
            'home' => $home,
            'away' => $away,
            'kickoff' => $starts->toDateTimeString(),
            'sport' => $fields['sport'] ?? null,
            'competition' => $fields['competition'] ?? null,
            'venue' => $fields['venue'] ?? null,
            'feed' => $feedKind === null ? null : $feed,
            'broadcaster' => $fields['broadcaster_name'] ?? null,
        ], 30, 95);

        // A fixture with no time to check against the source is the least trustable.
        if ($starts->lt(Carbon::now())) {
            $confidence = max(20, $confidence - 10);
        }

        return HarvestDraft::make(
            externalId: HarvestDraft::id('match', $home, $away, $starts->toDateString()),
            title: $title,
            fields: $fields,
            raw: HarvestDraft::slice($row, [
                'home', 'away', 'team_a', 'team_b', 'kickoff', 'date', 'starts_at', 'league',
                'competition', 'sport', 'venue', 'status', 'watch_url', 'feed_url',
            ]),
        )->with([
            'summary' => $starts->format('D j M, g:i a').' · '.$home.' vs '.$away
                .($feedKind === null ? ' · no feed yet' : ''),
            'source_url' => HarvestReader::url($row, ['url', 'link']) ?? $source->url,
            'license' => null,
            'attribution' => $fields['broadcaster_name'] ?? null,
            'confidence' => $confidence,
        ]);
    }

    /**
     * The player is chosen by the host of the address, because that is the only
     * thing about a feed URL a fixture feed can state. Anything not one of the
     * four known shapes is left out rather than guessed at.
     */
    private function feedKind(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }

        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $path = strtolower((string) parse_url($url, PHP_URL_PATH));

        if (str_contains($host, 'youtube.com') || str_contains($host, 'youtu.be')) {
            return LiveMatch::FEED_YOUTUBE;
        }

        if (str_contains($host, 'facebook.com') || str_contains($host, 'fb.watch')) {
            return LiveMatch::FEED_FACEBOOK;
        }

        if (str_ends_with($path, '.m3u8')) {
            return LiveMatch::FEED_HLS;
        }

        return str_contains($host, '/') ? null : LiveMatch::FEED_EMBED;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function access(array $row): string
    {
        $stated = HarvestReader::text($row, ['access', 'viewing', 'audience'], 20);

        return $stated !== null && in_array($stated, LiveMatch::ACCESS_LEVELS, true)
            ? $stated
            : LiveMatch::ACCESS_FREE;
    }
}
