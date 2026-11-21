<?php

namespace App\Modules\Live\Support;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;

/**
 * Where a schedule of fixtures comes from.
 *
 * Atutu holds no rights to a match, so the hub cannot invent a fixture list — it can
 * only read one that somebody else published. Two shapes are supported and nothing
 * else: a file inside this repository, which is what an operator edits by hand and
 * what every test runs against, and an HTTPS address whose host has been named in
 * config. A feed on an unlisted host is refused before a request leaves the box,
 * because the response of a fetch is data this app will write to its own tables.
 */
final class FixtureFeed
{
    /**
     * @return list<array<string, mixed>>
     */
    public function read(?string $source = null, ?string $target = null): array
    {
        $config = (array) config('atutu.live_hub.import');

        if (! ($config['enabled'] ?? true)) {
            throw new \RuntimeException('Fixture import is switched off (atutu.live_hub.import.enabled).');
        }

        $source = $source ?? (string) ($config['source'] ?? 'file');

        return match ($source) {
            'file' => $this->fromFile($target ?? (string) $config['path']),
            'url' => $this->fromUrl($target ?? ($config['url'] ?? null), (array) $config),
            default => throw new \RuntimeException("Unknown fixture source [{$source}]. Use file or url."),
        };
    }

    public function describe(?string $source = null, ?string $target = null): string
    {
        $config = (array) config('atutu.live_hub.import');
        $source = $source ?? (string) ($config['source'] ?? 'file');

        return $source === 'url'
            ? 'url:'.($target ?? (string) ($config['url'] ?? ''))
            : 'file:'.($target ?? (string) ($config['path'] ?? ''));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fromFile(string $relative): array
    {
        $path = $this->absolute($relative);

        if (! is_file($path)) {
            throw new \RuntimeException("The fixture file {$relative} is not there.");
        }

        return $this->decode((string) file_get_contents($path), $relative);
    }

    /**
     * A path is either the operator's own — `--path=/var Feeds/card.json` — or one
     * written down in config, relative to this app.
     */
    private function absolute(string $given): string
    {
        return preg_match('#^([a-zA-Z]:[\\\\/]|[\\\\/])#', $given) === 1
            ? $given
            : base_path(ltrim($given, '/\\'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fromUrl(?string $url, array $config): array
    {
        if (blank($url)) {
            throw new \RuntimeException('No fixture feed URL is configured.');
        }

        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $hosts = array_map(fn (string $allowed): string => strtolower($allowed), $config['hosts'] ?? []);

        if (strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https') {
            throw new \RuntimeException('A fixture feed must be fetched over https.');
        }

        if ($host === '' || ! in_array($host, $hosts, true)) {
            throw new \RuntimeException("The fixture host [{$host}] is not in atutu.live_hub.import.hosts.");
        }

        $response = Http::timeout(max(1, (int) $config['timeout_seconds']))
            ->acceptJson()
            ->get($url);

        if ($response->failed()) {
            throw new \RuntimeException('The fixture feed answered with '.$response->status().'.');
        }

        return $this->decode($response->body(), $url);
    }

    /**
     * A bare list or an object with a `fixtures` key — both are feeds a real partner
     * has published, and neither is worth arguing about at 2am.
     *
     * @return list<array<string, mixed>>
     */
    private function decode(string $body, string $origin): array
    {
        $payload = json_decode($body, true);

        if (! is_array($payload)) {
            throw new \RuntimeException("{$origin} is not JSON.");
        }

        $rows = Arr::has($payload, 'fixtures') ? (array) $payload['fixtures'] : $payload;

        if (! is_array($rows) || $rows === []) {
            throw new \RuntimeException("{$origin} lists no fixtures.");
        }

        return array_values(array_filter($rows, 'is_array'));
    }
}
