<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Sources;

use App\Modules\GrabIT\Exceptions\GrabFailed;
use App\Modules\GrabIT\Support\GrabHttp;
use App\Modules\GrabIT\Support\LinkKind;
use App\Modules\GrabIT\Support\Uris;
use Illuminate\Support\Facades\Cache;

/*
 * What a bare file link actually is.
 *
 * Three things have to be true before bytes move: the host agrees the address
 * is a file rather than a page, the extension is one this platform is willing to
 * hold, and the size is inside the cap. All three are answered by one probe, so
 * a member who pasted a login wall or a 40 KB HTML error gets a sentence instead
 * of a queue row that fails twice.
 *
 * Whether a host honours a Range request is remembered, because the parallel
 * engine needs to know before it commits twelve connections to a CDN that will
 * answer every one of them with the whole file.
 */
final class Probe
{
    public function __construct(
        private readonly GrabHttp $http,
    ) {}

    /**
     * @param  array<string, string>  $headers
     * @return array{url: string, filename: string, ext: string, size: int, contentType: string, site: string, ranges: bool, kind: string}
     */
    public function file(string $url, string $siteName = '', array $headers = []): array
    {
        $attempt = Uris::normalize($url);
        $found = $this->http->probe($attempt, $headers);
        $contentType = $this->declaredType($found['type']);
        $extension = $this->pickExtension($attempt, $found['name'], $contentType);

        Uris::assertExtensionAllowed($extension, $contentType);

        $bytes = (int) $found['bytes'];
        $cap = max(1048576, (int) config('grabit.limits.max_file_bytes', 536870912));

        if ($bytes > $cap) {
            throw GrabFailed::tooLarge(
                sprintf('That file is %s MB, over the %s MB limit this platform keeps.',
                    number_format($bytes / 1048576, 1),
                    number_format($cap / 1048576, 0),
                ),
                'A larger file belongs on the site that hosts it.',
            );
        }

        return [
            'url' => $found['final'],
            'filename' => $this->nameFor($attempt, $found['name'], $extension),
            'ext' => $extension,
            'size' => $bytes,
            'contentType' => $contentType,
            'site' => $siteName !== '' ? $siteName : Uris::hostOf($found['final']),
            'ranges' => (bool) $found['ranges'] || $this->supportsRange(Uris::hostOf($found['final'])),
            'kind' => LinkKind::keyOfStored($attempt, $extension, $contentType),
        ];
    }

    /**
     * Hosts this process has already seen answer a ranged request.
     */
    public function supportsRange(string $host): bool
    {
        return $this->rangeAnswer($host) === true;
    }

    /**
     * What this host said last time it was asked for part of a file, or null when
     * nobody has asked yet — a question the pump answers by asking.
     *
     * The note is a word rather than a boolean because a cache cannot tell a stored
     * `false` apart from a miss, and "has not been asked" and "refuses ranges" lead
     * the engine in opposite directions.
     */
    public function rangeAnswer(string $host): ?bool
    {
        if ($host === '') {
            return null;
        }

        return match ((string) Cache::get($this->rangeKey($host))) {
            'yes' => true,
            'no' => false,
            default => null,
        };
    }

    public function noteRange(string $host, bool $supported): void
    {
        if ($host === '') {
            return;
        }

        Cache::put(
            $this->rangeKey($host),
            $supported ? 'yes' : 'no',
            max(60, (int) config('grabit.parallel.range_memory_seconds', 3600)),
        );
    }

    /**
     * A host that refuses HEAD is not a host that refuses ranges, but an HTML
     * answer under any name is worth stopping at.
     */
    private function declaredType(string $contentType): string
    {
        $type = strtolower(trim(explode(';', $contentType)[0]));
        $denied = array_map(
            static fn (string $entry): string => strtolower(trim($entry)),
            (array) config('grabit.extensions.denied_content_types', []),
        );

        if ($type !== '' && in_array($type, $denied, true)) {
            throw GrabFailed::fileType(
                'That address is a web page, not a file. Open it in a browser and grab the file behind it.',
            );
        }

        return $type;
    }

    /**
     * The name the server offered wins, then the one the link carries, then the
     * one the content type implies — in that order, because a server that sets a
     * disposition name means it.
     */
    private function pickExtension(string $url, string $dispositionName, string $contentType): string
    {
        $fromName = $dispositionName === '' ? '' : Uris::extensionOf($dispositionName);

        if ($fromName !== '') {
            return $fromName;
        }

        return Uris::extensionOfUrl($url) !== ''
            ? Uris::extensionOfUrl($url)
            : Uris::extensionForType($contentType);
    }

    private function nameFor(string $url, string $dispositionName, string $extension): string
    {
        $name = Uris::safeName($dispositionName !== '' ? $dispositionName : Uris::nameFrom($url), 'download');

        if (Uris::extensionOf($name) === '' && $extension !== '') {
            $name .= '.'.$extension;
        }

        return $name;
    }

    private function rangeKey(string $host): string
    {
        return 'grabit:range:'.md5($host);
    }
}
