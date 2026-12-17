<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Publishers;

use App\Modules\Harvest\Contracts\ContentPublisher;
use App\Modules\Harvest\Models\HarvestItem;
use App\Modules\Harvest\Publishers\Concerns\MapsPayload;
use App\Modules\Harvest\Support\HarvestHttp;
use App\Modules\Harvest\Support\HarvestTargets;
use App\Modules\Harvest\Support\PublishResult;
use App\Modules\Shared\Uploads\ScansMedia;
use App\Modules\Shorts\Models\Short;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/*
 * Copying a licensed clip onto Atutu's own disk.
 *
 * This is the only publisher that moves bytes, and it does so because the player
 * serves files this app holds — there is no external embed in `ShortMedia`. So the
 * licence is checked before anything is fetched (the connector refuses an unlicensed
 * file, this refuses one whose size is over the cap) and the credit is written into
 * the caption: "Sunset over Inle Lake · Shot by U Maung Maung / CC BY-SA 4.0" is
 * what a member sees, not a row in a table.
 *
 * The clip belongs to the configured curator account, because `shorts.user_id` is
 * not nullable and a harvested clip is the platform's responsibility rather than a
 * random member's. Publishing it as somebody else's work would be worse than
 * stealing it. Its visibility is `public` because approving a clip in this queue is
 * the decision to show it; an approval that produced an invisible post would be an
 * approval nobody could see the result of.
 */
final class ShortPublisher implements ContentPublisher
{
    use MapsPayload;
    use ScansMedia;

    public function __construct(private readonly HarvestHttp $http) {}

    public function target(): string
    {
        return HarvestTargets::SHORT;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function findExisting(string $externalId, array $payload): ?Model
    {
        return Short::query()->where('video_path', $this->pathFor($externalId, $payload))->first();
    }

    public function publish(HarvestItem $item): PublishResult
    {
        $payload = (array) $item->payload;
        $url = $this->string($payload, 'video_url', 500);
        $license = $this->string($payload, 'license', 80);

        if ($url === null || $license === null) {
            throw new RuntimeException('A harvested clip needs both an address and a licence before it may be copied.');
        }

        $maxBytes = (int) config('harvest.media.max_bytes', 26214400);
        $declared = (int) ($payload['video_size'] ?? 0);

        if ($declared <= 0 || $declared > $maxBytes) {
            throw new RuntimeException('The clip is either unmeasured or over the harvest media cap.');
        }

        $owner = (int) config('harvest.curator_user_id', 0);

        if ($owner <= 0) {
            throw new RuntimeException(
                'No curator account is set (harvest.curator_user_id), so a harvested clip has nobody to belong to.',
            );
        }

        $disk = (string) config('harvest.media.disk', 'local');
        $path = $this->pathFor((string) $item->external_id, $payload);
        $hosts = $item->source?->allowedHosts() ?? [];

        // The address came from a third-party response, so it is re-checked against
        // the allow-list before this asks the box to fetch it.
        $this->http->assertAllowed($url, $hosts);
        $bytes = $this->http->download($url, $hosts, Storage::disk($disk)->path($path), $maxBytes);

        $this->queueMediaScan($disk, $path);

        $caption = $this->caption($payload, $item, $license);
        [$poster, $posterNote] = $this->poster($payload, $hosts, $disk, $path);

        $existing = $this->findExisting((string) $item->external_id, $payload);

        if ($existing instanceof Short) {
            $existing->fill(array_filter([
                'caption' => $caption,
                'topic' => $this->clip($payload['topic'] ?? null, 60),
                'tags' => $this->tags($payload),
                'video_size' => $bytes,
                'visibility' => Short::VISIBILITY_PUBLIC,
            ], static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []))->save();

            return PublishResult::updated($existing, 'Re-copied the clip for '.$existing->caption.'.');
        }

        $short = Short::create([
            'user_id' => $owner,
            'caption' => $caption,
            'topic' => $this->clip($payload['topic'] ?? null, 60),
            'tags' => $this->tags($payload),
            'video_path' => $path,
            'video_mime' => $this->clip($payload['video_mime'] ?? null, 120),
            'video_size' => $bytes,
            'duration_seconds' => $this->seconds($payload['duration_seconds'] ?? null),
            'width' => $this->pixels($payload['width'] ?? null),
            'height' => $this->pixels($payload['height'] ?? null),
            'poster_path' => $poster,
            'visibility' => Short::VISIBILITY_PUBLIC,
            'allow_comments' => true,
        ]);

        return PublishResult::created(
            $short,
            'Copied '.round($bytes / 1048576, 1).' MB under '.$license.'; credit is in the caption.'
                .($posterNote === null ? '' : ' '.$posterNote),
        );
    }

    /**
     * A clip's identity is the file it came from, so the object path is derived
     * from it instead of a random name. Re-approving the same Commons file
     * replaces the same path rather than filling the disk with copies.
     *
     * @param  array<string, mixed>  $payload
     */
    private function pathFor(string $externalId, array $payload): string
    {
        // Both halves are built by a connector out of somebody else's title, so
        // the alphabet is pinned before any of it reaches a filesystem path.
        $id = (string) preg_replace('/[^a-z0-9\/\-_.]/', '', Str::lower($externalId));
        $id = trim(str_replace(['..', '//'], ['', '/'], $id), '/');

        $extension = strtolower((string) pathinfo((string) parse_url($payload['video_url'] ?? '', PHP_URL_PATH), PATHINFO_EXTENSION));

        if (preg_match('/^[a-z0-9]{1,8}$/', $extension) !== 1) {
            $extension = 'webm';
        }

        return 'harvest/'.($id === '' ? 'clip' : $id).'.'.$extension;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function caption(array $payload, HarvestItem $item, string $license): string
    {
        $caption = $this->clip($payload['caption'] ?? $item->title, 320);
        $artist = $this->clip($payload['attribution'] ?? $item->attribution, 120);

        $credit = $artist === null ? $license : $artist.' / '.$license;
        $page = $this->clip($payload['page_url'] ?? $item->source_url, 200);

        return Str::limit(trim((string) $caption).' · '.$credit.($page === null ? '' : ' · '.$page), 500, '');
    }

    /**
     * A poster is worth one more request; a missing one is not worth failing the
     * clip over, because the player still has the first frame.
     *
     * @param  array<string, mixed>  $payload
     * @return array{0: ?string, 1: ?string} path and, if it did not copy, why
     */
    private function poster(array $payload, array $hosts, string $disk, string $videoPath): array
    {
        $url = $this->string($payload, 'poster_url', 500);

        if ($url === null) {
            return [null, null];
        }

        $path = Str::beforeLast($videoPath, '.').'-poster.jpg';

        try {
            $this->http->download($url, $hosts, Storage::disk($disk)->path($path), 1048576);
        } catch (RuntimeException $exception) {
            return [null, 'Poster left out: '.$exception->getMessage()];
        }

        $this->queueMediaScan($disk, $path);

        return [$path, null];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<string>|null
     */
    private function tags(array $payload): ?array
    {
        $tags = array_values(array_filter(array_map(
            static fn (mixed $tag): ?string => is_scalar($tag) ? Str::limit(trim((string) $tag), 40, '') : null,
            (array) ($payload['tags'] ?? []),
        )));

        return $tags === [] ? null : array_slice($tags, 0, 8);
    }

    /**
     * A duration the Shorts upload form would refuse is not stored as a fact about
     * the clip; the player does not re-check it, so a wrong number would stand.
     */
    private function seconds(mixed $value): ?int
    {
        $seconds = is_numeric($value) ? (int) $value : 0;
        $limit = (int) config('atutu.shorts.max_duration_seconds', 180) * 4;

        return $seconds > 0 && $seconds <= max(60, $limit) ? $seconds : null;
    }

    private function pixels(mixed $value): ?int
    {
        $pixels = is_numeric($value) ? (int) $value : 0;

        return $pixels > 0 && $pixels <= 8192 ? $pixels : null;
    }
}
