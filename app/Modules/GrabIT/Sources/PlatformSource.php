<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Sources;

use App\Modules\GrabIT\Contracts\Source;
use App\Modules\GrabIT\Support\GrabHttp;
use App\Modules\GrabIT\Support\Uris;
use Throwable;

/**
 * What every platform resolver shares: the hosts it claims, the switch that
 * turns it off, the identity the site expects to see, and the shape of a
 * quality ladder row.
 *
 * A resolver is a reader, never a writer. It turns one pasted address into the
 * truth about a post and stops; the bytes are the engine's problem.
 */
abstract class PlatformSource implements Source
{
    /**
     * Registered domains; a subdomain of one of these counts as this site.
     *
     * @var list<string>
     */
    protected array $domains = [];

    /** The `grabit.sources.*` key that powers this site's admin switch. */
    protected string $setting = '';

    /**
     * The default identity is the desktop browser an admin configured. Only a
     * host that answers nothing else overrides it — a request that advertises
     * Atutu to a social site is a request that gets the login wall.
     */
    protected string $userAgent = '';

    public function __construct(
        protected readonly GrabHttp $http,
        protected readonly Probe $probe,
    ) {}

    public function enabled(): bool
    {
        return $this->setting !== '' && (bool) config("grabit.sources.{$this->setting}", false);
    }

    /**
     * @return list<string>
     */
    public function hosts(): array
    {
        return $this->domains;
    }

    public function owns(string $url, string $host): bool
    {
        return $this->enabled() && Uris::hostIn($host, $this->domains);
    }

    /**
     * @param  array<string, string>  $extra
     * @return array<string, string>
     */
    protected function headers(string $referer = '', array $extra = []): array
    {
        $headers = [
            'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            'Accept-Language' => (string) config('grabit.accept_language', 'en-US,en;q=0.9'),
        ];

        if ($referer !== '') {
            $headers['Referer'] = $referer;
        }

        if ($this->userAgent !== '') {
            $headers['User-Agent'] = $this->userAgent;
        }

        return $headers + $extra;
    }

    /**
     * One rung of a ladder, in the shape the card and the queue both read.
     *
     * @return array<string, mixed>
     */
    protected function quality(string $value, string $label, ?int $bytes = null, string $container = ''): array
    {
        return ['value' => $value, 'label' => $label, 'bytes' => $bytes, 'container' => $container];
    }

    /**
     * The first address the host still serves.
     *
     * A social CDN names the same file on several edges, and an edge refusing a
     * request its neighbour answered is ordinary. Starting on a refusal would
     * cost the member a retry, so the candidates are asked which of them is
     * awake. When none says yes the head comes back anyway: the failure the
     * real transfer hits is the one worth showing, not a second-hand probe.
     *
     * @param  list<string>  $urls
     * @param  array<string, string>  $headers
     */
    protected function firstAnswering(array $urls, array $headers = []): string
    {
        $candidates = array_values(array_unique(array_filter(
            $urls,
            static fn (?string $url): bool => is_string($url) && str_starts_with($url, 'http'),
        )));

        if (count($candidates) < 2) {
            return $candidates[0] ?? '';
        }

        foreach (array_slice($candidates, 0, 4) as $url) {
            try {
                $this->http->probe($url, $headers);

                return $url;
            } catch (Throwable) {
                // The next edge, then the one after that.
            }
        }

        return $candidates[0];
    }

    /**
     * The first path segment that is a bare id, skipping the ones every site
     * puts in front of it.
     *
     * @param  list<string>  $skip
     */
    protected function segmentId(string $url, array $skip = [], string $pattern = '\d{6,25}'): string
    {
        foreach (Uris::segments($url) as $segment) {
            if ($segment === '' || in_array(strtolower($segment), $skip, true)) {
                continue;
            }

            if (preg_match('/^'.$pattern.'$/', $segment) === 1) {
                return $segment;
            }
        }

        return '';
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return list<array<string, mixed>>
     */
    protected function maps(array $value): array
    {
        return array_values(array_filter($value, static fn (mixed $row): bool => is_array($row)));
    }

    protected function text(mixed $value): string
    {
        return trim((string) $value);
    }

    protected function intOf(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            return (int) $value;
        }

        $digits = trim((string) $value);

        return $digits === '' ? null : (int) $digits;
    }

    /**
     * @param  list<string>  $urls
     * @return list<string>
     */
    protected function dedupe(array $urls): array
    {
        return array_values(array_unique(array_filter($urls, static fn (?string $url): bool => is_string($url) && $url !== '')));
    }
}
