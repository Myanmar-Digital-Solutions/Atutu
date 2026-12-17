<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Support;

use App\Modules\GrabIT\Contracts\Source;
use App\Modules\GrabIT\Exceptions\GrabFailed;
use App\Modules\GrabIT\Sources\DirectSource;
use App\Modules\GrabIT\Sources\FacebookSource;
use App\Modules\GrabIT\Sources\MediaSniffer;
use App\Modules\GrabIT\Sources\Probe;
use App\Modules\GrabIT\Sources\TiktokSource;
use App\Modules\GrabIT\Sources\XSource;
use App\Modules\GrabIT\Sources\YoutubeSource;

/*
 * Who answers which paste.
 *
 * Order is the whole design: a platform resolver first, the page sniffer after
 * it, and the direct probe last as the floor. A resolver only ever claims a host
 * it was written for, so a TikTok link cannot fall through to a generic probe
 * and quietly become an HTML page in somebody's queue.
 *
 * There is no Instagram resolver here, and adding one would be a guess: the
 * reference client never wrote one, because an anonymous Instagram post answers
 * with a login wall rather than a file. An Instagram link is still grabbed when
 * the paste points straight at the video, and turned down with the real reason
 * when it does not.
 *
 * The registry is built by hand rather than discovered because these classes are
 * the same shape and the container would not know which order to try them in.
 */
final class SourceRegistry
{
    /**
     * @param  list<Source>  $sources
     */
    public function __construct(
        private readonly array $sources,
    ) {}

    public static function make(): self
    {
        $http = new GrabHttp;
        $probe = new Probe($http);

        return new self([
            new YoutubeSource($http, $probe),
            new TiktokSource($http, $probe),
            new FacebookSource($http, $probe),
            new XSource($http, $probe),
            new MediaSniffer($http, $probe),
            new DirectSource($probe),
        ]);
    }

    /**
     * @return list<Source>
     */
    public function all(): array
    {
        return $this->sources;
    }

    public function find(string $url): Source
    {
        $attempt = Uris::normalize($url);
        $host = Uris::host($attempt);

        foreach ($this->sources as $source) {
            if ($source->enabled() && $source->owns($attempt, $host)) {
                return $source;
            }
        }

        // Only reachable when an operator has switched off every source, which
        // is a state the admin page shows but the API has to explain anyway.
        throw GrabFailed::turnedOff('every GrabIT source');
    }

    /**
     * The resolver a stored row was written by. A retry uses the same one rather
     * than re-guessing, so a link that was found through TikTok stays a TikTok
     * grab even if the host list changes underneath it.
     */
    public function forResolver(string $resolver): Source
    {
        foreach ($this->sources as $source) {
            if ($source->resolver() === $resolver) {
                return $source;
            }
        }

        if ($resolver !== 'direct') {
            // A row written by a resolver that no longer exists is re-read as
            // a plain link, which is the only claim still true about it.
            return $this->forResolver('direct');
        }

        throw GrabFailed::turnedOff('this kind of link');
    }

    /**
     * What the admin toggles and the member's settings screen draw.
     *
     * @return list<array{key: string, label: string, enabled: bool, hosts: string}>
     */
    public function states(): array
    {
        return array_map(static fn (Source $source): array => [
            'key' => $source->resolver(),
            'label' => $source->displayName(),
            'enabled' => $source->enabled(),
            'hosts' => $source->hosts() === [] ? 'any remaining link' : implode(', ', $source->hosts()),
        ], $this->sources);
    }
}
