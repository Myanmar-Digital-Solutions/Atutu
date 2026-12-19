<?php

namespace App\Modules\Voice\Support;

use App\Modules\Shared\Uploads\ScansMedia;
use App\Modules\Users\Models\User;
use App\Modules\Voice\Models\VoiceRecording;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Support\Number;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Where a recording lives, how long a link to it is good for, and what it costs to keep.
 *
 * Files are stored under the member's own id rather than a flat folder. A library is
 * private and grows for years, so the prefix is what makes "delete this person's
 * recordings" and "find the disk usage of this one account" cheap operations instead
 * of a table scan.
 *
 * The extension comes from the declared container, not from the uploaded filename:
 * a browser hands over a Blob with no name at all, and a `.webm` written by
 * MediaRecorder is Opus-in-WebM that fileinfo may report as video. The mime the client
 * sent is stored on the row and is what the response header uses.
 */
final class VoiceStorage
{
    use ScansMedia;

    /**
     * @var array<string, string>
     */
    private const EXTENSIONS = [
        'webm' => 'webm',
        'ogg' => 'ogg',
        'opus' => 'opus',
        'wav' => 'wav',
        'mp4' => 'm4a',
        'm4a' => 'm4a',
        'mp3' => 'mp3',
    ];

    /**
     * Whether this disk can mint its own presigned URLs.
     *
     * A local driver answers that question by throwing, and a library list signs a URL
     * per row, so the answer is remembered after the first attempt instead of being
     * bought with an exception each time.
     */
    private ?bool $presigns = null;

    public function diskName(): string
    {
        return (string) config('atutu.voice.disk', 'local');
    }

    public function disk(): \Illuminate\Contracts\Filesystem\Filesystem
    {
        return Storage::disk($this->diskName());
    }

    public function maxKb(): int
    {
        return max(64, (int) config('atutu.voice.max_kb', 204800));
    }

    public function libraryBytes(): int
    {
        return max(1, (int) config('atutu.voice.library_mb', 2048)) * 1024 * 1024;
    }

    public function urlTtl(): int
    {
        return max(60, (int) config('atutu.voice.url_ttl', 900));
    }

    public function extensionFor(?string $format, ?string $mime): string
    {
        $key = strtolower(trim((string) $format));

        if (isset(self::EXTENSIONS[$key])) {
            return self::EXTENSIONS[$key];
        }

        $subtype = strtolower((string) Str::after((string) $mime, '/'));
        $subtype = (string) preg_replace('/;.*$/', '', $subtype);

        return self::EXTENSIONS[$subtype] ?? 'bin';
    }

    /**
     * @return array{path: string, mime: string, bytes: int}
     */
    public function store(UploadedFile $file, User $user, ?string $format, ?string $mime): array
    {
        $extension = $this->extensionFor($format, $mime);
        $directory = trim((string) config('atutu.voice.prefix', 'voice'), '/').'/'.$user->id;
        $name = Str::uuid()->toString().'.'.$extension;

        $path = $file->storeAs($directory, $name, $this->diskName());
        $resolved = is_string($path) && $path !== '' ? $path : $directory.'/'.$name;

        $this->queueMediaScan($this->diskName(), $resolved);

        return [
            'path' => $resolved,
            'mime' => (string) ($mime ?: $file->getMimeType() ?: 'application/octet-stream'),
            'bytes' => (int) $file->getSize(),
        ];
    }

    public function delete(?string $path): void
    {
        if ($path === null || trim($path) === '') {
            return;
        }

        $this->disk()->delete($path);
    }

    public function exists(?string $path): bool
    {
        return $path !== null
            && trim($path) !== ''
            && $this->disk()->exists($path);
    }

    public function absolutePath(string $path): ?string
    {
        return $this->disk()->path($path);
    }

    public function url(VoiceRecording $recording, string $variant = 'auto'): ?string
    {
        return $this->signed($recording, $variant, []);
    }

    /**
     * The same link, asking for attachment disposition.
     *
     * Only the signed route can carry that: a presigned cloud URL's response overrides
     * are not portable across drivers, so a member on object storage gets the file and
     * the browser decides, which is what a download button needs anyway.
     */
    public function attachmentUrl(VoiceRecording $recording): ?string
    {
        return $this->signed($recording, 'original', ['download' => 1]);
    }

    /**
     * A time-limited link an <audio> element can open. Cloud disks sign their own;
     * a local one cannot, so the signature rides on the route that serves it.
     *
     * @param  string  $variant  `auto` follows the member's trim, `original` ignores it
     * @param  array<string, mixed>  $extra
     */
    private function signed(VoiceRecording $recording, string $variant, array $extra): ?string
    {
        $path = $variant === 'original' ? (string) $recording->path : $recording->effectivePath();

        if (! $this->exists($path)) {
            return null;
        }

        $expiresAt = now()->addSeconds($this->urlTtl());

        if ($extra === [] && $this->presigns !== false) {
            try {
                $signed = $this->disk()->temporaryUrl($path, $expiresAt);
                $this->presigns = true;

                return $signed;
            } catch (\Throwable) {
                $this->presigns = false;
                // The local driver has no presigning; fall through to the signed route.
            }
        }

        try {
            return URL::temporarySignedRoute('voice.audio', $expiresAt, [
                'recording' => $recording->id,
                'v' => $variant,
            ] + $extra);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The audio itself. `Response::file` gives a BinaryFileResponse, which honours
     * Range requests — that is what lets a member drag the seek bar of a one-hour
     * lecture without the browser refetching the whole file.
     */
    public function response(VoiceRecording $recording, string $variant = 'auto', bool $download = false): BinaryFileResponse
    {
        $path = $variant === 'original' ? (string) $recording->path : $recording->effectivePath();

        abort_unless($this->exists($path), 404);

        $mime = $variant === 'original'
            ? (string) $recording->mime
            : $recording->effectiveMime();

        $headers = [
            'Content-Type' => $mime ?: 'application/octet-stream',
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'private, max-age=120',
            'X-Content-Type-Options' => 'nosniff',
        ];

        if ($download) {
            $headers['Content-Disposition'] = 'attachment; filename="'.$this->filename($recording).'"';
        }

        $response = \Illuminate\Support\Facades\Response::file(
            $this->absolutePath($path),
            $headers,
        );

        /*
         * A BinaryFileResponse is constructed `$public = true`, and `setPublic()`
         * deletes the `private` directive it was handed. Without saying it again after
         * construction, a member's voice memo is served `max-age=120, public` and a
         * shared proxy may hold a private library outside the browser that earned it.
         */
        return $response->setPrivate();
    }

    public function filename(VoiceRecording $recording): string
    {
        $base = Str::of((string) ($recording->title ?: 'recording'))
            ->ascii()
            ->replaceMatches('/[^A-Za-z0-9._-]+/', '-')
            ->trim('-')
            ->limit(60, '')
            ->value();

        return ($base === '' ? 'recording' : $base)
            .'.'.$this->extensionFor($recording->format, $recording->effectiveMime());
    }

    /**
     * What one member's library is costing, so the recorder can say "4 minutes of
     * space left" instead of failing at the moment of saving.
     *
     * @return array{recordings: int, bytes: int, limit: int, seconds: int, remaining_bytes: int}
     */
    public function usage(User $user): array
    {
        $row = VoiceRecording::query()
            ->for($user)
            ->selectRaw('COUNT(*) as recordings')
            ->selectRaw('COALESCE(SUM(size_bytes), 0) as recorded')
            ->selectRaw('COALESCE(SUM(edit_bytes), 0) as trimmed')
            ->selectRaw('COALESCE(SUM(duration_ms), 0) as ms')
            ->first();

        $bytes = (int) $row?->recorded + (int) $row?->trimmed;
        $limit = $this->libraryBytes();

        return [
            'recordings' => (int) ($row?->recordings ?? 0),
            'bytes' => $bytes,
            'limit' => $limit,
            'seconds' => (int) intdiv((int) ($row?->ms ?? 0), 1000),
            'remaining_bytes' => max(0, $limit - $bytes),
        ];
    }

    /**
     * Human-sized remaining space, for the one line the recorder shows about storage.
     */
    public function remainingLabel(User $user): string
    {
        return Number::fileSize($this->usage($user)['remaining_bytes'], precision: 0);
    }
}
