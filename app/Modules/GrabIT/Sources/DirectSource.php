<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Sources;

use App\Modules\GrabIT\Contracts\ResolvedLink;
use App\Modules\GrabIT\Contracts\Source;
use App\Modules\GrabIT\Exceptions\GrabFailed;
use App\Modules\GrabIT\Support\LinkKind;
use App\Modules\GrabIT\Support\Uris;

/**
 * The spine: a link that is already a file.
 *
 * A PDF on a ministry site, an archive on a shop's CDN, a photo, an installer, a
 * bare .mp4 somebody exported from their own camera — none of these need a
 * platform's help, and they are the only grabs in this module that can be
 * trusted to still work tomorrow. Everything else in this directory exists
 * because a paste from a social app is a page, not a file.
 */
final class DirectSource implements Source
{
    public function __construct(
        private readonly Probe $probe,
    ) {}

    public function resolver(): string
    {
        return 'direct';
    }

    public function displayName(): string
    {
        return 'Direct file links';
    }

    public function enabled(): bool
    {
        return (bool) config('grabit.sources.direct', true);
    }

    public function hosts(): array
    {
        // No list: this source claims whatever the platform resolvers left.
        return [];
    }

    public function owns(string $url, string $host): bool
    {
        // Any address might be a file, which is exactly why this source is last
        // in the registry — it is the fallback, not the guess.
        return true;
    }

    /**
     * `$quality` has no meaning here — a direct link is one file at one size —
     * and `$mode` is only a filter: pulling sound out of a video is a transcode
     * this platform does not run, so audio mode asks for a file that already is.
     */
    public function resolve(string $url, string $quality = '', string $mode = 'file'): ResolvedLink
    {
        if (! $this->enabled()) {
            throw GrabFailed::turnedOff('Direct file links');
        }

        $file = $this->probe->file($url);

        if ($mode === 'audio' && LinkKind::keyOfStored($file['url'], $file['ext'], $file['contentType']) !== 'audio') {
            throw GrabFailed::audioUnsupported();
        }

        return ResolvedLink::make([
            'kind' => ResolvedLink::KIND_FILE,
            'sourceUrl' => Uris::normalize($url),
            'webpageUrl' => $file['url'],
            'url' => $file['url'],
            'resolver' => $this->resolver(),
            'host' => Uris::hostOf($file['url']),
            'title' => $file['filename'],
            'thumbnailUrl' => '',
            'file' => $file,
            'meta' => ['source' => 'direct'],
        ]);
    }
}
