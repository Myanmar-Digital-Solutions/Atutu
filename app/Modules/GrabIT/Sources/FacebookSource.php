<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Sources;

use App\Modules\GrabIT\Contracts\ResolvedLink;
use App\Modules\GrabIT\Exceptions\GrabFailed;
use App\Modules\GrabIT\Support\Uris;

/*
 * Facebook videos.
 *
 * Two pages are needed. The share link is followed as an old mobile browser — a
 * current desktop identity is answered with an HTTP 400 — which gives up the
 * video id and the open-graph tags a card shows. The id then goes to
 * `video/embed`, a page Facebook renders for third-party players and therefore
 * leaves readable: it carries the progressive MP4s. Those are muxed, which is
 * the only shape a service with no encoder can save, so the DASH tracks sitting
 * next to them are ignored on purpose.
 */
final class FacebookSource extends PlatformSource
{
    /**
     * @var list<string>
     */
    protected array $domains = ['facebook.com', 'fb.com', 'fb.watch'];

    protected string $setting = 'facebook';

    /** The identity Facebook's login-free pages still answer. */
    protected string $userAgent = 'Mozilla/5.0 (Linux; Android 4.1.1; Nexus 7 Build/JRO03D) '
        .'AppleWebKit/533.1 (KHTML, like Gecko) Version/4.0 Mobile Safari/533.1';

    public function resolver(): string
    {
        return 'facebook';
    }

    public function displayName(): string
    {
        return 'Facebook';
    }

    public function resolve(string $url, string $quality = '', string $mode = 'file'): ResolvedLink
    {
        if ($mode === 'audio') {
            throw GrabFailed::audioUnsupported();
        }

        $video = $this->load($url);
        $chosen = $this->pick($video['renditions'], $quality);
        $headers = $this->headers('https://www.facebook.com/');
        $bytes = $this->firstAnswering($this->mirrors($video['renditions'], $chosen), $headers);

        return ResolvedLink::make([
            'kind' => ResolvedLink::KIND_MEDIA,
            'sourceUrl' => $video['webpageUrl'],
            'resolver' => $this->resolver(),
            'url' => $bytes,
            'webpageUrl' => $video['webpageUrl'],
            'host' => Uris::hostOf($url),
            'title' => $video['title'],
            'uploader' => $video['uploader'],
            'durationSeconds' => $video['durationSeconds'],
            'thumbnailUrl' => $video['thumbnailUrl'],
            'qualities' => $this->ladder($video['renditions']),
            'file' => [
                'url' => $bytes,
                'ext' => 'mp4',
                'bytes' => $chosen['bytes'],
            ],
            'meta' => [
                'pick' => $quality,
                'headers' => $headers,
                'mirrors' => $this->mirrors($video['renditions'], $chosen),
            ],
        ]);
    }

    // ── pages ───────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function load(string $url): array
    {
        $headers = $this->headers('https://www.facebook.com/');
        $page = $this->http->page($url, $headers);
        $id = $this->videoId($page['final'] !== '' ? $page['final'] : $url)
            ?: $this->videoId($url)
            ?: $this->firstIdInPage($page['body']);

        if ($id === '') {
            throw GrabFailed::noVideo(
                'This Facebook page does not name a video.',
                'Paste the post link, the reel link, or the short fb.watch address.',
            );
        }

        $embed = $this->http->page('https://www.facebook.com/video/embed?video_id='.$id, $headers);

        if (str_contains(Uris::hostOf($embed['final']), 'login')) {
            throw GrabFailed::privatePost();
        }

        $renditions = $this->renditions($embed['body']);

        if ($renditions === []) {
            throw $this->failure($embed['body']);
        }

        $meta = $this->meta($page['body']);

        // The share page is the one that carries a name for the file; the embed
        // is the one that carries the bytes.
        $webpage = $meta['url'] ?? ('https://www.facebook.com/video.php?v='.$id);
        $title = $this->titleOf($meta, $id);

        return [
            'id' => $id,
            'webpageUrl' => $webpage,
            'title' => $title,
            'uploader' => $this->uploaderOf($meta),
            'thumbnailUrl' => $meta['image'] ?? ($this->sourceOf($this->unescape($embed['body']), 'thumb_src')
                ?? $this->posterOf($embed['body'])),
            'durationSeconds' => $this->durationOf($this->unescape($embed['body']))
                ?? (int) ($renditions[0]['seconds'] ?? 0),
            'renditions' => $renditions,
        ];
    }

    private function failure(string $html): GrabFailed
    {
        $text = strtolower($html);

        foreach (['isn\'t available', 'not available', 'no longer available', 'been removed'] as $word) {
            if (str_contains($text, $word)) {
                return GrabFailed::removed();
            }
        }

        if (str_contains($text, 'log in') || str_contains($text, 'sign up')) {
            return GrabFailed::privatePost();
        }

        return GrabFailed::siteChanged(
            'Facebook changed the page this grab reads.',
            'The video embed no longer names the file it used to.',
        );
    }

    // ── ids ─────────────────────────────────────────────────────────────────

    private function videoId(string $url): string
    {
        $params = Uris::params($url);

        foreach (['v', 'video_id'] as $key) {
            $value = $params[$key] ?? '';

            if (preg_match('/^\d{6,25}$/', $value) === 1) {
                return $value;
            }
        }

        $path = '/'.implode('/', Uris::segments($url));
        $query = (string) parse_url($url, PHP_URL_QUERY);
        $haystack = $query === '' ? $path : $path.'?'.$query;
        $pattern = '#(?:/videos/|/reels/|/reel/|/watch/|video\.php\?v=|share\.php\?v=|/share/video/)(\d{6,25})#';

        if (preg_match($pattern, $haystack, $match) === 1) {
            return $match[1];
        }

        // A trailing all-digits segment is an id on `/username/videos/123` too.
        foreach (array_reverse(Uris::segments($url)) as $segment) {
            if (preg_match('/^\d{10,25}$/', $segment) === 1) {
                return $segment;
            }
        }

        return '';
    }

    /**
     * A bare short link names its id inside the page it redirects to.
     */
    private function firstIdInPage(string $html): string
    {
        $pattern = '#(?:video_id|"vid"|videoID)\\\\?["\']?\s*[:=]\s*\\\\?["\']?(\d{10,25})#';

        return preg_match($pattern, $html, $match) === 1 ? $match[1] : '';
    }

    // ── renditions ──────────────────────────────────────────────────────────

    /**
     * The progressive MP4s the plugin player uses, best first.
     *
     * @return list<array{url: string, value: string, label: string, height: ?int, bytes: ?int, seconds: ?int}>
     */
    private function renditions(string $html): array
    {
        $unescaped = $this->unescape($html);
        $declared = $this->numberAfter($unescaped, '#data-video-height="(\d+)#');
        $rows = [];

        foreach ([['hd', 'HD'], ['sd', 'SD']] as [$value, $label]) {
            $url = $this->sourceOf($unescaped, $value.'_src');

            if ($url === null || ! str_starts_with($url, 'http')) {
                continue;
            }

            $efg = $this->efg($url);
            $tag = $this->tagOf($efg);

            // A split DASH track would be saved as a file the gallery cannot
            // play, so only the muxed progressive renditions count.
            if ($tag !== null && ! str_contains($tag, 'xpv_progressive')) {
                continue;
            }

            $seconds = $efg === null ? null : $this->numberAfter($efg, '#duration_s"\s*:\s*"?(\d{1,6})#');
            $height = $this->heightOf($tag) ?? ($rows === [] ? $declared : null);
            $rows[] = [
                'url' => $url,
                'value' => $value,
                'label' => $label,
                'height' => $height,
                'bytes' => $this->bytesOf($url, $seconds),
                'seconds' => $seconds,
            ];
        }

        return $rows;
    }

    /**
     * The player JSON arrives HTML-escaped and with escaped slashes inside the
     * quoted string, so both are undone before anything is matched.
     */
    private function unescape(string $html): string
    {
        return str_replace(
            ['&quot;', '\u002f', '\/', '\u0026', '\u0025', '&amp;'],
            ['"', '/', '/', '&', '%', '&'],
            $html,
        );
    }

    private function sourceOf(string $html, string $key): ?string
    {
        if (preg_match('#"'.preg_quote($key, '#').'"\s*:\s*"([^"]+)#', $html, $match) !== 1) {
            return null;
        }

        return $match[1] === '' ? null : $match[1];
    }

    private function posterOf(string $html): string
    {
        $pattern = '#<video[^>]*\s(?:poster|data-thumbnail-src)="([^"]+)#i';

        return preg_match($pattern, $html, $match) === 1 ? $match[1] : '';
    }

    /**
     * The JSON behind a stream URL's base64 `efg` parameter, which is where
     * Facebook states the shape and the length of the file it is serving.
     */
    private function efg(string $url): ?string
    {
        if (preg_match('#[?&]efg=([^&"\'\s<>\\\\]+)#', $url, $match) !== 1) {
            return null;
        }

        $padded = strtr(urldecode($match[1]), '-_', '+/');
        $decoded = base64_decode($padded, false);

        // A tag that cannot be read names nothing, so the caller falls back to
        // what the page declares instead of guessing a shape for the file.
        return $decoded === false || $decoded === '' ? null : $decoded;
    }

    private function tagOf(?string $efg): ?string
    {
        if ($efg === null) {
            return null;
        }

        return preg_match('#"vencode_tag"\s*:\s*"([^"]+)#', $efg, $match) === 1 ? $match[1] : null;
    }

    /**
     * `xpv_progressive.FACEBOOK..C3.720.dash_h264-basic-gen2_720p` for a muxed
     * file, `dash_ln_heaac_vbr3_audio` for a track that has no video at all.
     */
    private function heightOf(?string $tag): ?int
    {
        if ($tag === null || preg_match('#\.(\d{3,4})\.#', $tag, $match) !== 1) {
            return null;
        }

        $height = (int) $match[1];

        return $height >= 100 ? $height : null;
    }

    /**
     * The URL carries the bitrate the file was cut at, so the size can be
     * stated without asking the CDN — which refuses a HEAD often enough that
     * the ladder would otherwise show no size for the best row.
     */
    private function bytesOf(string $url, ?int $seconds): ?int
    {
        if ($seconds === null) {
            return null;
        }

        $bitrate = $this->numberAfter($url, '#[?&]bitrate=(\d{1,12})#');

        return $bitrate === null ? null : (int) round($bitrate / 8 * $seconds);
    }

    /**
     * `duration_s` sits in the plain JSON and inside the URL-encoded `efg` blob
     * that every progressive URL carries, so both spellings are read.
     */
    private function durationOf(string $html): ?int
    {
        foreach ([
            '#"duration_s"\s*:\s*"?(\d{1,6})#',
            '#duration_s%22%3A%22(\d{1,6})#',
            '#duration_s%22%3A(\d{1,6})#',
            '#\sdata-duration="(\d{1,6})"#',
        ] as $pattern) {
            $seconds = $this->numberAfter($html, $pattern);

            if ($seconds !== null) {
                return $seconds;
            }
        }

        return null;
    }

    private function numberAfter(string $source, string $pattern): ?int
    {
        if (preg_match($pattern, $source, $match) !== 1) {
            return null;
        }

        $value = (int) $match[1];

        return $value > 0 ? $value : null;
    }

    // ── page tags ───────────────────────────────────────────────────────────

    /**
     * Open-graph tags of the page a share link opened. The caption is what a
     * person would call the video, so the file gets that name.
     *
     * @return array<string, string>
     */
    private function meta(string $html): array
    {
        $page = str_replace(['&quot;', '\/', '&amp;'], ['"', '/', '&'], $html);
        $found = [];

        foreach (['title', 'description', 'url', 'image', 'site_name'] as $key) {
            $value = '';

            foreach ([
                '#<meta[^>]+property=["\']og:'.$key.'["\'][^>]+content=["\']([^"\']*)#i',
                '#<meta[^>]+content=["\']([^"\']*)["\'][^>]+property=["\']og:'.$key.'["\']#i',
            ] as $pattern) {
                if (preg_match($pattern, $page, $match) === 1) {
                    $value = html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    break;
                }
            }

            $value = trim($value);

            if ($value !== '') {
                $found[$key] = $value;
            }
        }

        return $found;
    }

    /**
     * A reel's `og:title` is a stats line — "520K views · 13K reactions | …" —
     * so the caption wins whenever Facebook gives one.
     *
     * @param  array<string, string>  $meta
     */
    private function titleOf(array $meta, string $id): string
    {
        $caption = $this->withoutDecoration($meta['description'] ?? '');

        if ($caption !== '') {
            return $caption;
        }

        $title = $this->withoutDecoration($meta['title'] ?? '');
        $afterStats = str_contains($title, ' | ')
            ? trim(substr($title, strrpos($title, ' | ') + 3))
            : $title;

        return $afterStats !== '' ? $afterStats : 'Facebook video '.$id;
    }

    /**
     * Leading emoji and arrows, which Facebook puts in front of every caption.
     */
    private function withoutDecoration(string $value): string
    {
        $clean = preg_replace(
            '/^[\x{1F000}-\x{1FAFF}\x{2190}-\x{2BFF}\x{FE0F}\x{200D}\s]+/u',
            '',
            $value,
        ) ?? $value;

        return trim((string) preg_replace('/\s+/u', ' ', $clean));
    }

    /**
     * The handle in a canonical `/rosasbriannarose2015/videos/…` address, which
     * is the closest thing an anonymous page offers to an author name.
     *
     * @param  array<string, string>  $meta
     */
    private function uploaderOf(array $meta): string
    {
        $reserved = ['reel', 'reels', 'video', 'videos', 'watch', 'share'];

        foreach (Uris::segments($meta['url'] ?? '') as $segment) {
            if ($segment === '' || in_array(strtolower($segment), $reserved, true)) {
                continue;
            }

            return $segment;
        }

        return $meta['site_name'] ?? 'Facebook';
    }

    // ── picks ───────────────────────────────────────────────────────────────

    /**
     * A named request is honoured exactly. A numeric one takes HD unless it
     * asks for less than the HD tier actually is, in which case SD is the only
     * lower file there is.
     *
     * @param  list<array<string, mixed>>  $renditions
     * @return array<string, mixed>
     */
    private function pick(array $renditions, string $quality): array
    {
        foreach ($renditions as $rendition) {
            if ((string) $rendition['value'] === $quality) {
                return $rendition;
            }
        }

        $wanted = (int) $quality;

        if ($wanted > 0 && count($renditions) > 1 && $wanted < (int) ($renditions[0]['height'] ?? 0)) {
            return $renditions[count($renditions) - 1];
        }

        return $renditions[0];
    }

    /**
     * @param  list<array<string, mixed>>  $renditions
     * @param  array<string, mixed>  $chosen
     * @return list<string>
     */
    private function mirrors(array $renditions, array $chosen): array
    {
        $urls = [(string) $chosen['url']];

        foreach ($renditions as $rendition) {
            $urls[] = (string) $rendition['url'];
        }

        return $this->dedupe($urls);
    }

    /**
     * @param  list<array<string, mixed>>  $renditions
     * @return list<array<string, mixed>>
     */
    private function ladder(array $renditions): array
    {
        $rows = [];

        foreach ($renditions as $rendition) {
            $height = $rendition['height'];
            $label = $height === null
                ? (string) $rendition['label']
                : $rendition['label'].' · '.$height.'p';

            $rows[] = $this->quality((string) $rendition['value'], $label, $rendition['bytes'], 'mp4');
        }

        return $rows;
    }
}
