<?php

namespace App\Modules\Live\Services;

use App\Modules\Live\Models\LiveMatch;
use App\Modules\Live\Support\FixtureFeed;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Writes somebody else's schedule into the hub, twice a day, without a human.
 *
 * The whole design falls out of one fact: the feed is not the authority on this
 * broadcast, the operator is. So an import only ever touches the columns a schedule
 * actually knows — kickoff, sides, venue, the broadcaster's address — and never a
 * score, a featured flag or a publication state a person decided. A fixture is
 * recognised by a slug built from its own identity, which makes the same feed read
 * twice a harmless repeat instead of a duplicate night on the schedule.
 */
final class FixtureImporter
{
    /** Columns a feed may overwrite on a fixture the hub already knows. */
    private const SYNCED = [
        'title', 'title_myanmar', 'sport', 'competition', 'stage',
        'contestant_a', 'contestant_b', 'venue', 'city', 'timezone',
        'starts_at', 'ends_at', 'feed_url', 'feed_kind', 'broadcaster_name',
        'replay_url', 'cover_image_url', 'access',
    ];

    public function __construct(private readonly FixtureFeed $feed) {}

    /**
     * @return array{source: string, read: int, created: int, updated: int, skipped: int, notes: list<string>}
     */
    public function import(bool $dryRun = false, int $limit = 0, ?string $source = null, ?string $target = null): array
    {
        $rows = $this->feed->read($source, $target);

        if ($limit > 0) {
            $rows = array_slice($rows, 0, $limit);
        }

        $report = [
            'source' => $this->feed->describe($source, $target),
            'read' => count($rows),
            'created' => 0,
            'updated' => 0,
            'skipped' => 0,
            'notes' => [],
        ];

        foreach ($rows as $index => $row) {
            $note = 'row '.((int) $index + 1);

            try {
                $attributes = $this->normalize($row);
            } catch (\Throwable $error) {
                $report['skipped']++;
                $report['notes'][] = $note.': '.$error->getMessage();

                continue;
            }

            $slug = (string) $attributes['slug'];
            $existing = LiveMatch::query()->where('slug', $slug)->withTrashed()->first();

            if ($existing !== null && $existing->trashed()) {
                $report['skipped']++;
                $report['notes'][] = $note.': an operator deleted this fixture, so it stays deleted.';

                continue;
            }

            if ($existing !== null) {
                $changes = array_values(array_filter(
                    self::SYNCED,
                    fn (string $key): bool => $this->differs($existing->getAttribute($key), $attributes[$key]),
                ));

                if ($changes === []) {
                    $report['skipped']++;
                    $report['notes'][] = $note.': already on the schedule exactly as listed.';

                    continue;
                }

                $report['updated']++;

                if (! $dryRun) {
                    $existing->forceFill(Arr::only($attributes, self::SYNCED))->save();
                }

                continue;
            }

            $report['created']++;

            if ($dryRun) {
                continue;
            }

            LiveMatch::query()->create($attributes);
        }

        $report['notes'] = array_slice($report['notes'], 0, 15);

        return $report;
    }

    /**
     * One feed row into one set of columns, or a reason the row is not a fixture.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function normalize(array $row): array
    {
        $title = Str::limit(trim((string) ($row['title'] ?? '')), 200, '');

        if ($title === '') {
            throw new \RuntimeException('has no title.');
        }

        $timezone = $this->timezone($row['timezone'] ?? null);
        $startsAt = $this->moment($row['starts_at'] ?? null, $timezone, 'kickoff');
        $endsAt = $this->moment($row['ends_at'] ?? null, $timezone, 'final whistle', false);

        $cut = (int) config('atutu.live_hub.import.max_days', 21);

        if ($startsAt->lt(now()->subDays($cut)) || $startsAt->gt(now()->addDays($cut))) {
            throw new \RuntimeException("kicks off ".$startsAt->toDateString().", outside the {$cut}-day import window.");
        }

        $feed = $this->feedUrl($row['feed_url'] ?? null);
        $contestants = [
            Str::limit(trim((string) ($row['contestant_a'] ?? $row['home'] ?? '')), 160, ''),
            Str::limit(trim((string) ($row['contestant_b'] ?? $row['away'] ?? '')), 160, ''),
        ];

        $sport = $this->sport($row['sport'] ?? null);
        $access = in_array($row['access'] ?? '', LiveMatch::ACCESS_LEVELS, true)
            ? (string) $row['access']
            : LiveMatch::ACCESS_FREE;

        return [
            'slug' => $this->slug((string) ($row['slug'] ?? ''), $sport, $contestants, $startsAt),
            'title' => $title,
            'title_myanmar' => filled($row['title_myanmar'] ?? null) ? Str::limit((string) $row['title_myanmar'], 200, '') : null,
            'sport' => $sport,
            'competition' => filled($row['competition'] ?? null) ? Str::limit((string) $row['competition'], 160, '') : null,
            'stage' => filled($row['stage'] ?? null) ? Str::limit((string) $row['stage'], 160, '') : null,
            'contestant_a' => $contestants[0] !== '' ? $contestants[0] : null,
            'contestant_b' => $contestants[1] !== '' ? $contestants[1] : null,
            'venue' => filled($row['venue'] ?? null) ? Str::limit((string) $row['venue'], 180, '') : null,
            'city' => filled($row['city'] ?? null) ? Str::limit((string) $row['city'], 120, '') : null,
            'timezone' => $timezone,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'feed_url' => $feed,
            'feed_kind' => $feed === null ? null : $this->feedKind($feed, (string) ($row['feed_kind'] ?? '')),
            'broadcaster_name' => filled($row['broadcaster'] ?? null) ? Str::limit((string) $row['broadcaster'], 160, '') : null,
            'replay_url' => $this->optionalUrl($row['replay_url'] ?? null),
            'cover_image_url' => $this->optionalUrl($row['cover_image_url'] ?? null),
            'access' => $access,
            // A listing nobody can watch is not a launch; it waits as a draft.
            'status' => $feed !== null && config('atutu.live_hub.import.auto_publish', true)
                ? LiveMatch::STATUS_PUBLISHED
                : LiveMatch::STATUS_DRAFT,
        ];
    }

    private function sport(mixed $value): string
    {
        $key = Str::lower(trim((string) $value));

        $alias = [
            'soccer' => LiveMatch::SPORT_FOOTBALL,
            'association football' => LiveMatch::SPORT_FOOTBALL,
            'basket' => LiveMatch::SPORT_BASKETBALL,
            'basketball' => LiveMatch::SPORT_BASKETBALL,
            'prizefight' => LiveMatch::SPORT_BOXING,
            'prize fight' => LiveMatch::SPORT_BOXING,
            'fighting' => LiveMatch::SPORT_MMA,
            'can cha' => LiveMatch::SPORT_LETHWEI,
            'gaming' => LiveMatch::SPORT_ESPORTS,
        ];

        $key = $alias[$key] ?? $key;

        return in_array($key, LiveMatch::SPORTS, true) ? $key : LiveMatch::SPORT_OTHER;
    }

    private function timezone(mixed $value): string
    {
        $name = trim((string) $value) ?: 'Asia/Yangon';

        try {
            new \DateTimeZone($name);
        } catch (\Throwable) {
            $name = 'Asia/Yangon';
        }

        return $name;
    }

    /**
     * A kickoff written in Yangon time has to reach the table as UTC, because that is
     * how every other timestamp on this app is compared. The feed's own zone is kept
     * in the `timezone` column so the hub can still show it to a member.
     */
    private function moment(mixed $value, string $timezone, string $what, bool $required = true): ?Carbon
    {
        if (blank($value)) {
            if ($required) {
                throw new \RuntimeException("has no {$what} time.");
            }

            return null;
        }

        try {
            $moment = Carbon::parse((string) $value, $timezone);
        } catch (\Throwable) {
            throw new \RuntimeException("has a {$what} nobody can read [{$value}].");
        }

        return $moment->setTimezone(config('app.timezone', 'UTC'));
    }

    private function feedUrl(mixed $value): ?string
    {
        $url = trim((string) $value);

        if ($url === '') {
            return null;
        }

        if (strlen($url) > 500 || ! preg_match('#^https?://#i', $url)) {
            throw new \RuntimeException('lists a feed address that is not http(s).');
        }

        return $url;
    }

    private function optionalUrl(mixed $value): ?string
    {
        $url = trim((string) $value);

        // A cosmetic address the feed gets wrong loses the picture, not the fixture.
        return preg_match('#^https?://#i', $url) === 1 && strlen($url) <= 500 ? $url : null;
    }

    /**
     * Whether the schedule really moved. Timestamps are compared as moments, because
     * a stored kickoff and a freshly parsed one are different objects describing the
     * same minute, and an import that cannot see that rewrites every row it reads.
     */
    private function differs(mixed $current, mixed $next): bool
    {
        if ($current instanceof \DateTimeInterface && $next instanceof \DateTimeInterface) {
            return $current->getTimestamp() !== $next->getTimestamp();
        }

        return (string) ($current ?? '') !== (string) ($next ?? '');
    }

    private function feedKind(string $url, string $claimed): string
    {
        if (in_array($claimed, LiveMatch::FEED_KINDS, true)) {
            return $claimed;
        }

        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $path = strtolower((string) parse_url($url, PHP_URL_PATH));

        return match (true) {
            str_contains($host, 'youtube.com') || str_contains($host, 'youtu.be') => LiveMatch::FEED_YOUTUBE,
            str_contains($host, 'facebook.com') || str_contains($host, 'fb.com') || str_contains($host, 'facebook.net') => LiveMatch::FEED_FACEBOOK,
            str_ends_with($path, '.m3u8') => LiveMatch::FEED_HLS,
            default => LiveMatch::FEED_EMBED,
        };
    }

    /**
     * @param  list<string|null>  $contestants
     */
    private function slug(string $given, string $sport, array $contestants, Carbon $startsAt): string
    {
        $base = Str::slug($given !== '' ? $given : implode(' ', array_filter([$sport, ...$contestants])).'-'.$startsAt->format('YmdHi'));

        return Str::limit($base !== '' ? $base : 'fixture', 170, '');
    }
}
