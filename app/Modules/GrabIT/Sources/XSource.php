<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Sources;

use App\Modules\GrabIT\Contracts\ResolvedLink;
use App\Modules\GrabIT\Exceptions\GrabFailed;
use App\Modules\GrabIT\Support\Uris;

/*
 * X (formerly Twitter) posts.
 *
 * `x.com` answers an anonymous visitor with a login wall, so the post id is read
 * out of the address and handed to the embed API that powers other people's
 * timelines. That endpoint replies with the same progressive MP4 ladder the
 * player uses — sound already inside the file, which is the only shape a
 * service with no encoder can save — and its CDN serves it to anyone who asks
 * with a browser's headers and a referer from the site itself.
 */
final class XSource extends PlatformSource
{
    /**
     * @var list<string>
     */
    protected array $domains = ['x.com', 'twitter.com'];

    protected string $setting = 'x';

    public function resolver(): string
    {
        return 'x';
    }

    public function displayName(): string
    {
        return 'X';
    }

    public function resolve(string $url, string $quality = '', string $mode = 'file'): ResolvedLink
    {
        if ($mode === 'audio') {
            throw GrabFailed::audioUnsupported();
        }

        $post = $this->load($url);
        $chosen = $this->pick($post['renditions'], $quality);
        $headers = $this->headers($post['webpageUrl']);
        $bytes = $this->firstAnswering($this->mirrors($post['renditions'], $chosen), $headers);

        return ResolvedLink::make([
            'kind' => ResolvedLink::KIND_MEDIA,
            'sourceUrl' => $post['webpageUrl'],
            'resolver' => $this->resolver(),
            'url' => $bytes,
            'webpageUrl' => $post['webpageUrl'],
            'host' => Uris::hostOf($url),
            'title' => $post['title'],
            'uploader' => $post['uploader'],
            'durationSeconds' => $post['durationSeconds'],
            'viewCount' => $post['viewCount'],
            'publishedAt' => $post['publishedAt'],
            'thumbnailUrl' => $post['thumbnailUrl'],
            'qualities' => $this->ladder($post['renditions']),
            'file' => [
                'url' => $bytes,
                'ext' => 'mp4',
            ],
            'meta' => [
                'pick' => $quality,
                'headers' => $headers,
                'mirrors' => $this->mirrors($post['renditions'], $chosen),
            ],
        ]);
    }

    // ── fetch ───────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function load(string $url): array
    {
        $id = $this->postId($url);

        if ($id === '') {
            throw GrabFailed::noVideo(
                'This address does not carry an X post number.',
                'Paste the link of the post itself — x.com/user/status/1234567890.',
            );
        }

        $decoded = $this->http->json($this->resultUrl($id), $this->headers('https://x.com/'));

        if ($decoded === []) {
            // An empty object is what the endpoint answers for a post that no
            // longer exists; there is nothing in it to explain the gap.
            throw GrabFailed::removed();
        }

        $video = is_array($decoded['video'] ?? null) ? $decoded['video'] : [];
        $renditions = $this->renditions($video['variants'] ?? null);

        if ($renditions === []) {
            throw $this->failure($decoded);
        }

        $user = is_array($decoded['user'] ?? null) ? $decoded['user'] : [];
        $handle = $this->text($user['screen_name'] ?? '');
        $duration = $this->intOf($video['durationMs'] ?? null);

        return [
            'id' => $id,
            'webpageUrl' => $handle === ''
                ? 'https://x.com/i/status/'.$id
                : 'https://x.com/'.$handle.'/status/'.$id,
            'title' => $this->titleOf($decoded, $id),
            'uploader' => $this->text($user['name'] ?? '') !== ''
                ? $this->text($user['name'])
                : ($handle === '' ? 'X' : '@'.$handle),
            'thumbnailUrl' => $this->text($video['poster'] ?? ''),
            'durationSeconds' => $duration === null ? 0 : (int) round($duration / 1000),
            'viewCount' => (int) ($this->intOf($decoded['viewCount'] ?? $decoded['ncv'] ?? null) ?? 0),
            'publishedAt' => $this->dateOf($decoded['created_at'] ?? null),
            'renditions' => $renditions,
        ];
    }

    /**
     * The embed API refuses a request that carries no `token` at all but never
     * checks its value, so the post id doubles as one.
     */
    private function resultUrl(string $id): string
    {
        return 'https://cdn.syndication.twimg.com/tweet-result?id='.$id.'&token='.$id.'&lang=en';
    }

    private function postId(string $url): string
    {
        $segments = Uris::segments($url);
        $path = '/'.implode('/', $segments);

        if (preg_match('#/status(?:es)?/(\d{3,20})#', $path, $match) === 1) {
            return $match[1];
        }

        $bare = $segments === [] ? '' : (string) end($segments);

        return preg_match('/^\d{8,20}$/', $bare) === 1 ? $bare : '';
    }

    private function failure(array $decoded): GrabFailed
    {
        $shape = strtolower((string) json_encode($decoded, JSON_PARTIAL_OUTPUT_ON_ERROR));

        foreach (['tombstone', 'isn\'t available', 'not available', 'protected', 'suspended', 'deleted'] as $word) {
            if (str_contains($shape, $word)) {
                return GrabFailed::removed();
            }
        }

        foreach (['login', 'verify', 'sensitive'] as $word) {
            if (str_contains($shape, $word)) {
                return GrabFailed::privatePost();
            }
        }

        return GrabFailed::noVideo(
            'This X post has no video the site publishes as a file.',
            'A GIF or a photo is a different grab — paste its own image link.',
        );
    }

    // ── ladder ──────────────────────────────────────────────────────────────

    /**
     * The progressive MP4s, best first.
     *
     * X states no length for a rendition, so the ladder offers heights and the
     * engine learns the size from the header of the file it is about to pull.
     *
     * @return list<array{url: string, height: ?int}>
     */
    private function renditions(mixed $raw): array
    {
        $rows = [];

        foreach (is_array($raw) ? $raw : [] as $variant) {
            if (! is_array($variant)) {
                continue;
            }

            if ($this->text($variant['type'] ?? $variant['content_type'] ?? '') !== 'video/mp4') {
                continue;
            }

            $src = $this->text($variant['src'] ?? $variant['url'] ?? '');

            if (! str_starts_with($src, 'http')) {
                continue;
            }

            $rows[$src] = ['url' => $src, 'height' => $this->heightOf($src)];
        }

        $rows = array_values($rows);
        usort($rows, static fn (array $a, array $b): int => ($b['height'] ?? 0) <=> ($a['height'] ?? 0));

        return $rows;
    }

    /**
     * `…/vid/avc1/1920x1080/abc.mp4` → 1080.
     */
    private function heightOf(string $url): ?int
    {
        if (preg_match('#/(\d{3,4})x(\d{3,4})/#', $url, $match) !== 1) {
            return null;
        }

        $height = (int) $match[2];

        return $height >= 100 ? $height : null;
    }

    /**
     * Exact height, else the closest one under what was asked for — a smaller
     * file beats a failed job.
     *
     * @param  list<array{url: string, height: ?int}>  $renditions
     * @return array{url: string, height: ?int}
     */
    private function pick(array $renditions, string $quality): array
    {
        $wanted = (int) $quality;

        if ($wanted > 0) {
            foreach ($renditions as $rendition) {
                if ((int) ($rendition['height'] ?? 0) <= $wanted) {
                    return $rendition;
                }
            }
        }

        return $renditions[0];
    }

    /**
     * @param  list<array{url: string, height: ?int}>  $renditions
     * @param  array{url: string}  $chosen
     * @return list<string>
     */
    private function mirrors(array $renditions, array $chosen): array
    {
        $urls = [$chosen['url']];

        foreach ($renditions as $rendition) {
            $urls[] = $rendition['url'];
        }

        return $this->dedupe($urls);
    }

    /**
     * @param  list<array{url: string, height: ?int}>  $renditions
     * @return list<array<string, mixed>>
     */
    private function ladder(array $renditions): array
    {
        $rows = [];

        foreach ($renditions as $rendition) {
            $height = $rendition['height'];

            if ($height === null) {
                continue;
            }

            $rows[] = $this->quality((string) $height, $height.'p', null, 'mp4');
        }

        if ($rows === []) {
            $rows[] = $this->quality('best', 'Best', null, 'mp4');
        }

        return $rows;
    }

    /**
     * The first line of the post, which is what a person would call it.
     *
     * @param  array<string, mixed>  $decoded
     */
    private function titleOf(array $decoded, string $id): string
    {
        $text = preg_split('/\R/', $this->withoutLinks($this->text($decoded['text'] ?? '')))[0] ?? '';
        $text = trim($text);

        return $text !== '' ? $text : 'X post '.$id;
    }

    /**
     * Trailing `pic.x.com/…` and `t.co/…` addresses that X pastes into every
     * body would otherwise end up inside the file name.
     */
    private function withoutLinks(string $text): string
    {
        return trim((string) preg_replace(
            '/\s*(?:https?:\/\/|pic\.(?:x\.com|twitter\.com)\/|t\.co\/)\S+/',
            ' ',
            $text,
        ));
    }

    private function dateOf(mixed $value): ?string
    {
        $text = $this->text($value);

        if ($text === '') {
            return null;
        }

        $time = strtotime($text);

        return $time === false ? null : date('Y-m-d', $time);
    }
}
