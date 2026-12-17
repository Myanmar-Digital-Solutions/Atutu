<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Contracts;

use App\Modules\GrabIT\Support\Uris;

/*
 * What a resolver hands back, and nothing else.
 *
 * The reference app calls this shape an inspect result: one of three kinds — a
 * file, a single media, a playlist — each with the fields its own screen draws.
 * A resolver that could not decide throws instead of returning an empty link, so
 * a queue row is never waiting on a page that had nothing in it.
 *
 * Two projections come out of this object: the columns of `grabit_links` (what
 * was found, kept for the record and for a retry) and the columns of
 * `grabit_grabs` (what is about to be pulled, including the bytes URL and the
 * expiry that decides whether the pull has to ask again first).
 */
final class ResolvedLink
{
    public const KIND_FILE = 'file';

    public const KIND_MEDIA = 'media';

    public const KIND_PLAYLIST = 'playlist';

    /**
     * @param  array<int, array<string, mixed>>  $qualities
     * @param  array<int, array<string, mixed>>  $entries
     * @param  array<string, mixed>  $file
     * @param  array<string, mixed>  $audio
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $sourceUrl,
        public readonly string $resolver,
        public readonly string $url,
        public readonly string $webpageUrl,
        public readonly string $host,
        public readonly string $title,
        public readonly string $uploader,
        public readonly int $durationSeconds,
        public readonly int $viewCount,
        public readonly ?string $publishedAt,
        public readonly string $description,
        public readonly bool $isLive,
        public readonly string $thumbnailUrl,
        public readonly array $qualities = [],
        public readonly array $entries = [],
        public readonly array $file = [],
        public readonly array $audio = [],
        public readonly array $meta = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function make(array $data): self
    {
        $sourceUrl = (string) ($data['sourceUrl'] ?? $data['webpageUrl'] ?? $data['url'] ?? '');
        $webpageUrl = (string) ($data['webpageUrl'] ?? $sourceUrl);
        $kind = (string) ($data['kind'] ?? self::KIND_MEDIA);

        return new self(
            kind: in_array($kind, [self::KIND_FILE, self::KIND_MEDIA, self::KIND_PLAYLIST], true)
                ? $kind
                : self::KIND_MEDIA,
            sourceUrl: $sourceUrl,
            resolver: (string) ($data['resolver'] ?? 'direct'),
            url: (string) ($data['url'] ?? ''),
            webpageUrl: $webpageUrl,
            host: (string) ($data['host'] ?? '') !== '' ? (string) $data['host'] : Uris::hostOf($webpageUrl),
            title: trim((string) ($data['title'] ?? '')),
            uploader: trim((string) ($data['uploader'] ?? '')),
            durationSeconds: max(0, (int) ($data['durationSeconds'] ?? 0)),
            viewCount: max(0, (int) ($data['viewCount'] ?? 0)),
            publishedAt: ($data['publishedAt'] ?? null) === null ? null : substr((string) $data['publishedAt'], 0, 10),
            description: trim((string) ($data['description'] ?? '')),
            isLive: (bool) ($data['isLive'] ?? false),
            thumbnailUrl: (string) ($data['thumbnailUrl'] ?? ''),
            qualities: array_values((array) ($data['qualities'] ?? [])),
            entries: array_values((array) ($data['entries'] ?? [])),
            file: (array) ($data['file'] ?? []),
            audio: (array) ($data['audio'] ?? []),
            meta: (array) ($data['meta'] ?? []),
        );
    }

    /**
     * The one address the engine pulls from. A playlist points at its first
     * entry because a queue row has to be a single file.
     */
    public function bytesUrl(): string
    {
        if ($this->url !== '') {
            return $this->url;
        }

        if ($this->kind === self::KIND_FILE) {
            return (string) ($this->file['url'] ?? '');
        }

        if ($this->kind === self::KIND_MEDIA && $this->audio !== []) {
            return (string) ($this->audio['url'] ?? '');
        }

        return (string) ($this->entries[0]['url'] ?? '');
    }

    public function filename(): string
    {
        $name = (string) ($this->file['filename'] ?? '');

        if ($name !== '') {
            return $name;
        }

        $extension = $this->extension();

        return Uris::safeName($this->title !== '' ? $this->title : $this->host, 'download')
            .($extension === '' ? '' : '.'.$extension);
    }

    public function extension(): string
    {
        if ($this->kind === self::KIND_FILE) {
            return strtolower(ltrim((string) ($this->file['ext'] ?? ''), '.'));
        }

        if ($this->kind === self::KIND_MEDIA && $this->audio !== []) {
            return strtolower((string) ($this->audio['format'] ?? 'm4a'));
        }

        return strtolower((string) ($this->file['ext'] ?? 'mp4'));
    }

    /**
     * The best label the reference shows for this link: the height the member
     * asked for, the top of the ladder when they asked for "best", or "Audio"
     * when the choice was a sound rather than a picture.
     */
    public function qualityLabel(string $choice): string
    {
        if ($this->audio !== [] && ($choice === 'audio' || $choice === 'm4a')) {
            return 'Audio';
        }

        if ($this->qualities === []) {
            return $choice === '' ? '' : ucfirst($choice);
        }

        if ($choice === '' || $choice === 'best') {
            return (string) ($this->qualities[0]['label'] ?? '');
        }

        foreach ($this->qualities as $quality) {
            if ((string) ($quality['value'] ?? '') === $choice) {
                return (string) ($quality['label'] ?? $choice);
            }
        }

        // A member who asked for 1080 in a place that only serves 360 gets the
        // size actually downloaded, not a promise the row cannot keep.
        return (string) ($this->qualities[0]['label'] ?? '');
    }

    /**
     * @return array<string, mixed>
     */
    public function linkColumns(): array
    {
        return [
            'final_url' => $this->webpageUrl !== '' ? $this->webpageUrl : $this->sourceUrl,
            'host' => $this->host !== '' ? $this->host : Uris::hostOf($this->sourceUrl),
            'resolver' => $this->resolver,
            'kind' => $this->kind,
            'site' => $this->resolver,
            'title' => mb_substr($this->title !== '' ? $this->title : $this->host, 0, 255),
            'uploader' => mb_substr($this->uploader, 0, 120),
            'duration_seconds' => $this->durationSeconds,
            'view_count' => $this->viewCount,
            'published_at' => $this->publishedAt,
            'description' => $this->description === '' ? null : mb_substr($this->description, 0, 5000),
            'is_live' => $this->isLive,
            'thumbnail_url' => mb_substr($this->thumbnailUrl, 0, 1024) ?: null,
            'file_name' => mb_substr($this->filename(), 0, 191),
            'file_ext' => mb_substr($this->extension(), 0, 12) ?: null,
            'file_bytes' => $this->estimatedBytes(),
            // A plain array, not `json_encode`d here: both models cast `meta` to an
            // array, and Eloquent encodes a string it is given as a value too, which
            // would store the whole thing quoted and unreadable.
            'meta' => [
                'qualities' => array_slice($this->qualities, 0, 12),
                'entries' => count($this->entries),
                'entry_list' => array_slice($this->entries, 0, 50),
                'audio' => $this->audio,
                'source' => $this->meta['source'] ?? null,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function grabColumns(string $requested = ''): array
    {
        $filename = $this->filename();

        return [
            'kind' => $this->kind,
            'mode' => $this->audio !== [] ? 'audio' : 'file',
            'source_url' => mb_substr($this->bytesUrl(), 0, 1024),
            'stream_url' => mb_substr($this->bytesUrl(), 0, 1024),
            'stream_host' => Uris::hostOf($this->bytesUrl()) ?: $this->host,
            'resolved_at' => now(),
            'resolver' => $this->resolver,
            'site' => $this->resolver,
            'title' => mb_substr($this->title !== '' ? $this->title : $filename, 0, 255),
            'quality' => mb_substr($this->qualityLabel($requested) ?: 'source', 0, 16),
            'format_id' => mb_substr((string) ($requested !== '' ? $requested : ($this->file['itag'] ?? '')), 0, 24) ?: null,
            // Both are NOT NULL with a blank default: the sound a member did not ask
            // for is no track, not a null track.
            'audio_format' => mb_substr((string) ($this->audio['format'] ?? ''), 0, 8),
            'audio_bitrate' => mb_substr((string) ($this->audio['bitrate'] ?? ''), 0, 8),
            'container' => mb_substr($this->extension(), 0, 12),
            'filename' => mb_substr($filename, 0, 191),
            'bytes_total' => $this->estimatedBytes(),
            'max_bytes' => $this->byteCap(),
            'meta' => [
                'source_url' => $this->sourceUrl,
                'webpage_url' => $this->webpageUrl,
                'thumb' => $this->thumbnailUrl,
                'uploader' => $this->uploader,
                'duration' => $this->durationSeconds,
                'reresolve' => $this->meta['reresolve'] ?? $this->sourceUrl,
                'headers' => $this->meta['headers'] ?? null,
                'mirrors' => array_slice((array) ($this->meta['mirrors'] ?? []), 0, 8),
                'expires_at' => $this->meta['expires_at'] ?? null,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function inspectPayload(): array
    {
        return [
            'kind' => $this->kind,
            'url' => $this->bytesUrl(),
            'webpageUrl' => $this->webpageUrl,
            'title' => $this->title,
            'uploader' => $this->uploader,
            'duration' => $this->durationSeconds,
            'thumbnail' => $this->thumbnailUrl,
            'extractor' => $this->resolver,
            'viewCount' => $this->viewCount,
            'uploadDate' => $this->publishedAt,
            'description' => $this->description,
            'isLive' => $this->isLive,
            'qualities' => array_map(static fn (array $row): array => [
                'value' => (string) ($row['value'] ?? ''),
                'label' => (string) ($row['label'] ?? ''),
                'estimatedSize' => (int) ($row['bytes'] ?? 0),
                'container' => (string) ($row['container'] ?? ''),
            ], $this->qualities),
            'entries' => array_map(static fn (array $row): array => [
                'id' => (string) ($row['id'] ?? ''),
                'url' => (string) ($row['url'] ?? ''),
                'title' => (string) ($row['title'] ?? ''),
                'duration' => (int) ($row['duration'] ?? 0),
                'thumbnail' => (string) ($row['thumbnail'] ?? ''),
                'index' => (int) ($row['index'] ?? 0),
            ], $this->entries),
            'count' => $this->kind === self::KIND_PLAYLIST ? count($this->entries) : null,
            'file' => $this->kind === self::KIND_FILE ? [
                'url' => (string) ($this->file['url'] ?? $this->url),
                'filename' => $this->filename(),
                'ext' => $this->extension(),
                'size' => (int) ($this->file['size'] ?? 0),
                'contentType' => (string) ($this->file['contentType'] ?? ''),
                'site' => $this->host,
            ] : null,
            'audio' => $this->audio === [] ? null : [
                'url' => (string) ($this->audio['url'] ?? ''),
                'format' => (string) ($this->audio['format'] ?? 'm4a'),
                'bitrate' => (string) ($this->audio['bitrate'] ?? ''),
                'size' => (int) ($this->audio['size'] ?? 0),
            ],
        ];
    }

    /**
     * Bytes this link is expected to weigh, zero when the site did not say.
     */
    public function estimatedBytes(): int
    {
        if ($this->kind === self::KIND_FILE) {
            return max(0, (int) ($this->file['size'] ?? 0));
        }

        if ($this->audio !== []) {
            return max(0, (int) ($this->audio['size'] ?? 0));
        }

        if ($this->qualities !== []) {
            return max(0, (int) ($this->qualities[0]['bytes'] ?? 0));
        }

        return 0;
    }

    /**
     * The highest byte count this grab may write. Known sizes get their own
     * number plus a little room for what a site rounds; unknown sizes get the
     * platform cap, which is what actually stops a runaway.
     */
    public function byteCap(): int
    {
        $cap = max(1048576, (int) config('grabit.limits.max_file_bytes', 536870912));
        $known = $this->estimatedBytes();

        if ($known <= 0) {
            return $cap;
        }

        return (int) min($cap, max($known + 1048576, $known * 1.05));
    }
}
