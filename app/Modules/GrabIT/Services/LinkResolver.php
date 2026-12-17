<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Services;

use App\Modules\GrabIT\Contracts\ByteStream;
use App\Modules\GrabIT\Contracts\ResolvedLink;
use App\Modules\GrabIT\Exceptions\GrabFailed;
use App\Modules\GrabIT\Models\GrabitLink;
use App\Modules\GrabIT\Support\SourceRegistry;
use App\Modules\GrabIT\Support\Uris;
use App\Modules\Users\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;

/*
 * A paste in, a recorded link out.
 *
 * The paste is stored before the page is read, because the read is the slow part
 * and a member who closed the tab mid-read should still find their link in the
 * list with the reason it failed. Nothing here throws for a site's sake: a private
 * post, a dead video and a blocked host all end as an `error` row the card can
 * draw, and only text that could never be a link — empty, absurdly long, an
 * address inside the private network — is refused outright.
 *
 * Dedupe is per member on `url_hash`, which is what the unique index is keyed on:
 * a second paste of the same address returns the row that already carries the
 * title, rather than asking the site the same question twice.
 */
final class LinkResolver
{
    public function __construct(
        private readonly SourceRegistry $sources,
        private readonly GrabitFiles $files,
        private readonly ByteStream $stream,
    ) {}

    public function resolve(User $user, string $paste, string $source = GrabitLink::SOURCE_MANUAL): GrabitLink
    {
        $url = Uris::normalize($paste);

        if ($url === '') {
            throw GrabFailed::emptyLink();
        }

        if (strlen($url) > Uris::MAX_LENGTH) {
            throw GrabFailed::unsafe('That link is too long to open.');
        }

        $userId = (int) $user->getKey();
        $existing = GrabitLink::query()->ownedBy($userId)->where('url_hash', GrabitLink::hashOf($url))->first();

        if ($existing !== null && $existing->status === GrabitLink::STATUS_READY) {
            return $existing;
        }

        $link = $existing ?? $this->record($userId, $url, $source);

        return $this->read($link, fn () => $this->sources->find($url)->resolve($url));
    }

    /**
     * Ask the site again. A retry uses the resolver the row was found with, so a
     * TikTok link does not become a generic probe because an operator switched a
     * source off and back on in between.
     */
    public function retry(GrabitLink $link): GrabitLink
    {
        $url = $link->retryUrl();

        $link->forceFill([
            'status' => GrabitLink::STATUS_RESOLVING,
            'error' => null,
            'error_code' => null,
            'hint' => null,
        ])->save();

        return $this->read($link, fn () => $this->sources->forResolver((string) $link->resolver)->resolve($url));
    }

    /**
     * The bytes behind a link, asked again for the size the member chose.
     *
     * A choice is made after the inspect and a site's file link is good for minutes,
     * so the queue row is built from a fresh answer rather than from anything the
     * paste kept. The link row is refreshed with the same answer, which is what makes
     * a second grab of the same link cheap.
     */
    public function choice(GrabitLink $link, string $quality = '', string $mode = 'file'): ResolvedLink
    {
        $url = $link->retryUrl();
        $resolved = $this->sources->forResolver((string) $link->resolver)->resolve($url, $quality, $mode);

        $link->forceFill($resolved->linkColumns() + ['status' => GrabitLink::STATUS_READY, 'resolved_at' => now()])->save();

        return $resolved;
    }

    /**
     * One entry of a playlist, read as the file it is.
     *
     * The list row keeps its own record: an entry is a different video with a
     * different expiry, so nothing about the playlist itself changes here.
     */
    public function entry(GrabitLink $link, string $url, string $quality = '', string $mode = 'file'): ResolvedLink
    {
        return $this->sources->forResolver((string) $link->resolver)->resolve($url, $quality, $mode);
    }

    /**
     * The member's own paste history, newest first.
     *
     * @param  array<string, mixed>  $filters
     */
    public function paginate(User $user, array $filters = [], int $perPage = 20): LengthAwarePaginator
    {
        $status = trim((string) ($filters['status'] ?? ''));
        $host = trim((string) ($filters['host'] ?? ''));
        $search = trim((string) ($filters['q'] ?? ''));
        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%';

        return GrabitLink::query()
            ->ownedBy((int) $user->getKey())
            ->when($status !== '', static fn (Builder $q): Builder => $q->where('status', $status))
            ->when($host !== '', static fn (Builder $q): Builder => $q->where('host', $host))
            ->when($search !== '', static fn (Builder $q): Builder => $q->where(
                static fn (Builder $i): Builder => $i->where('title', 'like', $like)->orWhere('url', 'like', $like),
            ))
            ->orderByDesc('id')
            ->paginate(max(1, min(50, $perPage)))
            ->withQueryString();
    }

    private function record(int $userId, string $url, string $source): GrabitLink
    {
        $row = new GrabitLink([
            'user_id' => $userId,
            'url' => $url,
            'url_hash' => GrabitLink::hashOf($url),
            'host' => Uris::hostOf($url),
            'source' => $source,
            'status' => GrabitLink::STATUS_RESOLVING,
        ]);

        try {
            $row->save();
        } catch (QueryException) {
            // Two tabs pasting the same link: the first row wins and is reused.
            return GrabitLink::query()->ownedBy($userId)->where('url_hash', GrabitLink::hashOf($url))->firstOrFail();
        }

        return $row;
    }

    /**
     * @param  callable(): ResolvedLink  $resolve
     */
    private function read(GrabitLink $link, callable $resolve): GrabitLink
    {
        try {
            $resolved = $resolve();
        } catch (GrabFailed $exception) {
            $link->markError($exception->reason, $exception->getMessage(), $exception->hint);

            return $link;
        } catch (\Throwable $exception) {
            report($exception);
            $link->markError('failed', 'Atutu could not read that link.', 'Try again in a moment.');

            return $link;
        }

        $link->forceFill($resolved->linkColumns() + [
            'attempts' => (int) $link->attempts + 1,
        ])->save();

        $link->markReady($this->keepThumbnail($link));

        return $link;
    }

    /**
     * Re-serve the frame from Atutu.
     *
     * The CDN that handed us a thumbnail usually refuses the same request when it
     * arrives from a member's browser, so the picture is copied once into the
     * private disk and named by an unguessable token the public route reads.
     */
    private function keepThumbnail(GrabitLink $link): ?string
    {
        $url = (string) $link->thumbnail_url;

        if ($url === '' || ! str_starts_with($url, 'http') || $link->thumbnail_path !== null) {
            return null;
        }

        $ceiling = max(32768, (int) config('grabit.thumbnail_max_bytes', 327680));

        try {
            $answer = $this->stream->peek($url, $link->host === '' ? [] : ['Referer' => 'https://'.$link->host]);
        } catch (\Throwable) {
            return null;
        }

        $type = strtolower(trim(explode(';', (string) ($answer['type'] ?? ''))[0]));

        if (! str_starts_with($type, 'image/') || strlen((string) ($answer['body'] ?? '')) > $ceiling) {
            return null;
        }

        $token = Uris::randomToken();
        $path = $this->files->thumbPath((int) $link->user_id, $token)
            .'.'.Uris::extensionForType($type);

        if ($path === '' || $this->files->disk()->put($path, (string) $answer['body']) === false) {
            return null;
        }

        $link->forceFill(['thumbnail_path' => $path])->save();

        return $token;
    }

    /**
     * The card the client draws for one paste.
     *
     * @return array<string, mixed>
     */
    public function payload(GrabitLink $link): array
    {
        $meta = is_array($link->meta) ? $link->meta : [];

        return [
            'id' => (int) $link->id,
            'url' => (string) $link->url,
            'host' => (string) $link->host,
            'resolver' => (string) $link->resolver,
            'source' => (string) $link->source,
            'status' => (string) $link->status,
            'kind' => $link->kind(),
            'title' => $link->displayTitle(),
            'uploader' => (string) $link->uploader,
            'duration' => (int) $link->duration_seconds,
            'views' => (int) ($link->view_count ?? 0),
            'published_at' => $link->published_at?->toDateString(),
            'is_live' => $link->isLiveStream(),
            'description' => (string) ($link->description ?? ''),
            'thumbnail' => $link->thumbnailRef(),
            'file' => [
                'name' => (string) $link->file_name,
                'ext' => (string) $link->file_ext,
                'bytes' => (int) ($link->file_bytes ?? 0),
            ],
            'qualities' => array_values((array) ($meta['qualities'] ?? [])),
            'entries' => array_values((array) ($meta['entry_list'] ?? [])),
            'entry_count' => (int) ($meta['entries'] ?? 0),
            'error' => $link->error === null ? null : [
                'code' => (string) $link->error_code,
                'message' => (string) $link->error,
                'hint' => (string) ($link->hint ?? ''),
            ],
            'attempts' => (int) $link->attempts,
            'grab_count' => $link->grabs()->count(),
            'created_at' => $link->created_at?->toIso8601String(),
            'resolved_at' => $link->resolved_at?->toIso8601String(),
        ];
    }
}
