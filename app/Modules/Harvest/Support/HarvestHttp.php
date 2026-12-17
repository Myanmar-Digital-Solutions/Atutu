<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/*
 * The only door the harvester uses to leave this machine.
 *
 * Everything a fetch returns is data the platform is being asked to store and show,
 * so the checks run before the request rather than after the response: https only,
 * no credentials or ports in the URL, and a host that somebody named in a source or
 * in `harvest.hosts`. A redirect is a second request, not a free pass, so it is
 * re-checked hop by hop.
 *
 * Refusals are exceptions with a sentence an operator can act on, because they end
 * up in `harvest_sources.last_error` and in the queue's Failed tab.
 */
final class HarvestHttp
{
    private const MAX_HOPS = 3;

    /**
     * @param  array<string, mixed>  $query
     */
    public function get(string $url, array $hosts, array $query = []): Response
    {
        return $this->send('get', $url, $hosts, $query, []);
    }

    /**
     * @param  array<string, mixed>  $form
     */
    public function post(string $url, array $hosts, array $form): Response
    {
        return $this->send('post', $url, $hosts, [], $form);
    }

    /**
     * A binary body (a clip) written to disk after both size checks pass.
     */
    public function download(string $url, array $hosts, string $absolutePath, int $maxBytes): int
    {
        $response = $this->get($url, $hosts);

        if ($response->failed()) {
            throw new RuntimeException("The file at {$url} answered with ".$response->status().'.');
        }

        $declared = (int) $response->header('Content-Length');

        if ($declared > $maxBytes) {
            throw new RuntimeException(sprintf(
                'The file is %s MB, over the %s MB harvest media cap.',
                number_format($declared / 1048576, 1),
                number_format($maxBytes / 1048576, 1),
            ));
        }

        $body = $response->body();

        if (strlen($body) > $maxBytes) {
            throw new RuntimeException('The file is larger than the harvest media cap.');
        }

        $directory = dirname($absolutePath);

        if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException("The download directory {$directory} could not be made.");
        }

        if (@file_put_contents($absolutePath, $body) === false) {
            throw new RuntimeException("The download {$absolutePath} could not be written.");
        }

        return strlen($body);
    }

    /**
     * @param  list<string>  $hosts
     */
    public function assertAllowed(string $url, array $hosts): string
    {
        if ($hosts === []) {
            throw new RuntimeException('This source lists no hosts, so nothing may be fetched from it.');
        }

        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw new RuntimeException("The source URL {$url} is not a valid address.");
        }

        if (strtolower((string) $parts['scheme']) !== 'https') {
            throw new RuntimeException('A harvest source must be fetched over https.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new RuntimeException('A harvest source URL may not carry credentials.');
        }

        if (isset($parts['port']) && (int) $parts['port'] !== 443) {
            throw new RuntimeException('A harvest source may only be reached on the standard https port.');
        }

        $host = strtolower((string) $parts['host']);
        $allowed = array_map(
            static fn (string $entry): string => strtolower(trim($entry)),
            $hosts,
        );

        if (! in_array($host, $allowed, true)) {
            throw new RuntimeException("The host [{$host}] is not allowed for this source.");
        }

        return $url;
    }

    public function hostOf(string $url): string
    {
        return strtolower((string) parse_url($url, PHP_URL_HOST));
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $form
     */
    private function send(string $method, string $url, array $hosts, array $query, array $form): Response
    {
        $attempt = $url;
        $hops = 0;

        while (true) {
            $this->assertAllowed($attempt, $hosts);

            $response = $this->request($method, $attempt, $query, $form);

            if ($this->isRedirect($response)) {
                $target = (string) $response->header('Location');

                if ($target === '' || $hops >= self::MAX_HOPS) {
                    throw new RuntimeException('The source redirected without a usable address.');
                }

                $attempt = $this->absolute($target, $attempt);
                $hops++;

                continue;
            }

            $this->guardSize($response, $attempt);

            return $response;
        }
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $form
     */
    private function request(string $method, string $url, array $query, array $form): Response
    {
        $pending = Http::withHeaders(['User-Agent' => (string) config('harvest.user_agent')])
            ->timeout(max(1, (int) config('harvest.timeout_seconds', 20)))
            ->accept('application/json, text/html;q=0.9, */*;q=0.8')
            // Following a redirect ourselves is what keeps each hop checked.
            ->withOptions([
                'allow_redirects' => false,
                'http_errors' => false,
            ]);

        $proxy = trim((string) config('harvest.proxy', ''));

        if ($proxy !== '') {
            $pending = $pending->proxy(['http' => $proxy, 'https' => $proxy]);
        }

        if ($query !== []) {
            $pending = $pending->withQueryParameters($query);
        }

        try {
            return $method === 'post'
                ? $pending->asForm()->post($url, $form)
                : $pending->get($url);
        } catch (ConnectionException $exception) {
            throw new RuntimeException("The source at {$url} could not be reached: {$exception->getMessage()}");
        }
    }

    private function isRedirect(Response $response): bool
    {
        return in_array($response->status(), [301, 302, 303, 307, 308], true)
            && trim((string) $response->header('Location')) !== '';
    }

    private function absolute(string $target, string $from): string
    {
        if (Str::startsWith($target, ['http://', 'https://'])) {
            return $target;
        }

        $parts = parse_url($from);

        return rtrim((string) ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? ''), '/').'/'.ltrim($target, '/');
    }

    /*
     * A 4 MB JSON document that turns into 40,000 rows is not a feed, and a
     * response this size is not worth holding in memory on a shared XAMPP box.
     */
    private function guardSize(Response $response, string $url): void
    {
        $max = max(65536, (int) config('harvest.max_response_bytes', 3145728));
        $declared = (int) $response->header('Content-Length');

        if ($declared > $max) {
            throw new RuntimeException(sprintf(
                '%s returned %s MB, over the %s MB harvest response cap.',
                $url,
                number_format($declared / 1048576, 1),
                number_format($max / 1048576, 1),
            ));
        }

        if (strlen($response->body()) > $max) {
            throw new RuntimeException("{$url} is larger than the harvest response cap.");
        }
    }
}
