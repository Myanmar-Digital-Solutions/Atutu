<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Sources;

use App\Modules\GrabIT\Contracts\ResolvedLink;
use App\Modules\GrabIT\Exceptions\GrabFailed;
use App\Modules\GrabIT\Support\Uris;

/*
 * TikTok posts.
 *
 * The page carries the whole post inside a JSON script blob, and that blob names
 * every CDN address the video exists at — the signed edge address the page was
 * minted for, the same file on two or three neighbouring edges, the tier list the
 * player switches between, and a logo-burned render that is only worth taking
 * when everything else has refused. No cookie and no signature work is needed
 * here: an anonymous desktop visitor is handed the same list the web player uses.
 */
final class TiktokSource extends PlatformSource
{
    /**
     * @var list<string>
     */
    protected array $domains = ['tiktok.com', 'douyin.com'];

    protected string $setting = 'tiktok';

    /** Where TikTok has put the payload so far, newest shape first. */
    private const BLOBS = [
        '__UNIVERSAL_DATA_FOR_REHYDRATION__',
        '__NON_HTML_DATA_INIT__',
        'SIGI_STATE',
        '__NEXT_DATA__',
    ];

    public function resolver(): string
    {
        return 'tiktok';
    }

    public function displayName(): string
    {
        return 'TikTok';
    }

    public function resolve(string $url, string $quality = '', string $mode = 'file'): ResolvedLink
    {
        if ($mode === 'audio') {
            // TikTok publishes one muxed MP4 with the sound already inside it
            // and Atutu ships no encoder to take the sound back out, so
            // promising an M4A here would write a file that is not what was
            // asked for.
            throw GrabFailed::audioUnsupported();
        }

        $item = $this->load($url);
        $chosen = $this->pick($item, $quality);
        $headers = $this->headers($item['webpageUrl']);
        $bytes = $this->firstAnswering($this->mirrors($item, $chosen), $headers);

        if ($bytes === '') {
            throw GrabFailed::noStreams('TikTok listed this post without a file to pull.');
        }

        return ResolvedLink::make([
            'kind' => ResolvedLink::KIND_MEDIA,
            'sourceUrl' => $item['sourceUrl'],
            'resolver' => $this->resolver(),
            'url' => $bytes,
            'webpageUrl' => $item['webpageUrl'],
            'host' => Uris::hostOf($url),
            'title' => $item['title'],
            'uploader' => $item['uploader'],
            'durationSeconds' => $item['durationSeconds'],
            'viewCount' => $item['viewCount'],
            'publishedAt' => $item['publishedAt'],
            'thumbnailUrl' => $item['thumbnailUrl'],
            'qualities' => $this->ladder($item),
            'file' => [
                'url' => $bytes,
                'filename' => $item['filename'],
                'ext' => 'mp4',
                'bytes' => $chosen['bytes'],
            ],
            'meta' => [
                'pick' => $quality,
                'headers' => $headers,
                'mirrors' => $this->mirrors($item, $chosen),
            ],
        ]);
    }

    // ── page ────────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function load(string $url): array
    {
        $page = $this->http->page($url, $this->headers());
        $blob = $this->blob($page['body']);

        if ($blob === null) {
            throw GrabFailed::noVideo(
                'No TikTok post was found inside this page.',
                'Paste the address from the video itself, or use the Share button in the TikTok app.',
            );
        }

        $detail = $this->detail($blob);
        $struct = $this->struct($detail, $this->videoId($url) ?: $this->videoId($page['final']));

        if ($struct === null) {
            throw $this->failure($detail, $page['final'] !== '' ? $page['final'] : $url);
        }

        return $this->item($struct, $page['final'] !== '' ? $page['final'] : $url);
    }

    /**
     * @return ?array<string, mixed>
     */
    private function blob(string $html): ?array
    {
        foreach (self::BLOBS as $id) {
            if (preg_match('/<script[^>]*id="'.preg_quote($id, '/').'".*?>(.*?)<\/script>/s', $html, $match) !== 1) {
                continue;
            }

            $decoded = json_decode(trim($match[1]), true);

            if (is_array($decoded) && $decoded !== []) {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $blob
     * @return ?array<string, mixed>
     */
    private function detail(array $blob): ?array
    {
        $scope = $blob['__DEFAULT_SCOPE__'] ?? null;

        if (is_array($scope)) {
            foreach (['webapp.video-detail', 'webapp.item-detail', 'webapp.challenge-detail'] as $key) {
                if (is_array($scope[$key] ?? null)) {
                    return $scope[$key];
                }
            }
        }

        return is_array($blob['ItemModule'] ?? null) ? $blob['ItemModule'] : null;
    }

    /**
     * @param  ?array<string, mixed>  $detail
     * @return ?array<string, mixed>
     */
    private function struct(?array $detail, string $videoId): ?array
    {
        if ($detail === null) {
            return null;
        }

        $info = $detail['itemInfo'] ?? null;

        if (is_array($info) && is_array($info['itemStruct'] ?? null)) {
            return $info['itemStruct'];
        }

        if ($videoId !== '' && is_array($detail[$videoId] ?? null)) {
            return $detail[$videoId];
        }

        // The legacy payload keyed its items by id; anything that carries a
        // `video` node is a post, and one post per page is all this reads.
        foreach ($detail as $value) {
            if (is_array($value) && is_array($value['video'] ?? null)) {
                return $value;
            }
        }

        return null;
    }

    private function videoId(string $url): string
    {
        foreach (array_reverse(Uris::segments($url)) as $segment) {
            if (preg_match('/^\d{15,20}$/', $segment) === 1) {
                return $segment;
            }
        }

        $params = Uris::params($url);

        foreach (['item_id', 'vid', 'video_id'] as $key) {
            $value = $params[$key] ?? '';

            if (preg_match('/^\d{15,20}$/', $value) === 1) {
                return $value;
            }
        }

        return '';
    }

    // ── item ────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $struct
     * @return array<string, mixed>
     */
    private function item(array $struct, string $pageUrl): array
    {
        $video = $struct['video'] ?? null;

        if (! is_array($video)) {
            throw GrabFailed::noVideo('This TikTok entry has no video attached to it.');
        }

        $play = $this->dedupe([
            ...$this->urlsOf($video['playAddr'] ?? null),
            ...$this->urlsOf($video['PlayAddrStruct'] ?? null),
        ]);

        if ($play === []) {
            throw GrabFailed::noStreams('TikTok listed this post without a file to pull.');
        }

        $author = is_array($struct['author'] ?? null) ? $struct['author'] : [];
        $stats = is_array($struct['statsV2'] ?? null)
            ? $struct['statsV2']
            : (is_array($struct['stats'] ?? null) ? $struct['stats'] : []);
        $handle = $this->text($author['uniqueId'] ?? '');
        $description = $this->text($struct['desc'] ?? '');
        $id = $this->text($struct['id'] ?? $struct['videoId'] ?? '') ?: $this->videoId($pageUrl);
        $created = $this->intOf($struct['createTime'] ?? null);
        $title = $description !== '' ? $description : ($handle === '' ? 'TikTok' : '@'.$handle);

        return [
            'id' => $id,
            'title' => $title,
            'uploader' => $handle === '' ? $this->text($author['nickname'] ?? '') : '@'.$handle,
            'sourceUrl' => $pageUrl,
            'webpageUrl' => $this->text($struct['shareUrl'] ?? '') ?: $this->canonical($pageUrl, $id, $handle),
            'thumbnailUrl' => $this->urlsOf($video['cover'] ?? null)[0]
                ?? $this->urlsOf($video['originCover'] ?? null)[0]
                ?? $this->urlsOf($video['dynamicCover'] ?? null)[0]
                ?? '',
            'durationSeconds' => $this->intOf($video['duration'] ?? null) ?? 0,
            'viewCount' => (int) ($this->text($stats['playCount'] ?? '') ?: 0),
            'publishedAt' => $created === null ? null : date('Y-m-d', $created),
            'filename' => preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', Uris::safeName($title, 'tiktok-'.$id)).'.mp4',
            'original' => ['urls' => $play, 'bytes' => $this->intOf($video['size'] ?? null), 'height' => $this->shortSide($video)],
            'watermarked' => $this->dedupe($this->urlsOf($video['downloadAddr'] ?? null)),
            'gears' => $this->gears($video['bitrateInfo'] ?? null),
        ];
    }

    /**
     * `bitrateInfo` repeats one tier across several CDN hosts. The picker wants
     * one entry per height, keeping the largest copy of it with all of its
     * mirrors, best first.
     *
     * @return list<array{urls: list<string>, bytes: ?int, height: int}>
     */
    private function gears(mixed $raw): array
    {
        $byHeight = [];

        foreach (is_array($raw) ? $raw : [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $addr = $entry['PlayAddr'] ?? null;

            if (! is_array($addr)) {
                continue;
            }

            $urls = $this->dedupe($this->urlsOf($addr));

            if ($urls === []) {
                continue;
            }

            $short = $this->minDimension(
                $this->intOf($addr['Width'] ?? null),
                $this->intOf($addr['Height'] ?? null),
            );

            if ($short === null || $short <= 0) {
                continue;
            }

            $bytes = $this->intOf($addr['DataSize'] ?? null);
            $kept = $byHeight[$short] ?? null;

            if ($kept === null || (int) $bytes > (int) ($kept['bytes'] ?? 0)) {
                $byHeight[$short] = ['urls' => $urls, 'bytes' => $bytes, 'height' => $short];
            }
        }

        krsort($byHeight);

        return array_values($byHeight);
    }

    /**
     * TikTok's `Height` is the long edge on a portrait post, so the label a
     * member reads comes from whichever side is smaller.
     *
     * @param  array<string, mixed>  $video
     */
    private function shortSide(array $video): ?int
    {
        return $this->minDimension(
            $this->intOf($video['width'] ?? null),
            $this->intOf($video['height'] ?? null),
        );
    }

    private function minDimension(?int $a, ?int $b): ?int
    {
        if ($a === null || $a <= 0) {
            return $b !== null && $b > 0 ? $b : null;
        }

        if ($b === null || $b <= 0) {
            return $a;
        }

        return min($a, $b);
    }

    /**
     * The address of the post itself, without the share tracking pasted onto
     * it: that junk changes per person, and a job that stores it re-resolves a
     * link the member never sent.
     */
    private function canonical(string $pageUrl, string $id, string $handle): string
    {
        $path = '/'.implode('/', Uris::segments($pageUrl));

        if (preg_match('#/video/\d+$#', $path) === 1) {
            $scheme = strtolower((string) parse_url($pageUrl, PHP_URL_SCHEME)) ?: 'https';
            $host = strtolower((string) parse_url($pageUrl, PHP_URL_HOST)) ?: 'www.tiktok.com';
            $port = (int) parse_url($pageUrl, PHP_URL_PORT);

            return Uris::build(
                $scheme,
                $host,
                $port > 0 ? $port : ($scheme === 'http' ? 80 : 443),
                rawurldecode($path),
            );
        }

        return $handle === ''
            ? 'https://www.tiktok.com/video/'.$id
            : 'https://www.tiktok.com/@'.$handle.'/video/'.$id;
    }

    // ── picks ───────────────────────────────────────────────────────────────

    /**
     * The exact tier if TikTok publishes it, the closest one under what was
     * asked for if it does not, and the original file when no height was named
     * at all — a smaller download beats a failed job.
     *
     * @param  array<string, mixed>  $item
     * @return array{urls: list<string>, bytes: ?int, height: int|null}
     */
    private function pick(array $item, string $quality): array
    {
        $wanted = (int) $quality;

        if ($wanted > 0) {
            foreach ($item['gears'] as $gear) {
                if ((int) $gear['height'] === $wanted) {
                    return $gear;
                }
            }

            $below = array_values(array_filter(
                $item['gears'],
                static fn (array $gear): bool => (int) $gear['height'] <= $wanted,
            ));

            if ($below !== []) {
                return $below[0];
            }
        }

        return $item['original'];
    }

    /**
     * Every address the post offers for one pick, closest match first.
     *
     * The mirrors are not the same contract: the signed edge address was minted
     * for the client that fetched the page, while the redirector address hands
     * the file to whichever edge can serve it now. The logo render goes last —
     * the same picture with the @handle burned in still beats no file, but only
     * once every clean address has refused.
     *
     * @param  array<string, mixed>  $item
     * @param  array{urls: list<string>}  $chosen
     * @return list<string>
     */
    private function mirrors(array $item, array $chosen): array
    {
        $urls = [...$chosen['urls'], ...$item['original']['urls']];

        foreach ($item['gears'] as $gear) {
            $urls = [...$urls, ...$gear['urls']];
        }

        return $this->dedupe([...$urls, ...$item['watermarked']]);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return list<array<string, mixed>>
     */
    private function ladder(array $item): array
    {
        $rows = [$this->quality('best', 'Best', $item['original']['bytes'])];

        foreach ($item['gears'] as $gear) {
            $rows[] = $this->quality((string) $gear['height'], $gear['height'].'p', $gear['bytes']);
        }

        return $rows;
    }

    /**
     * A private, taken-down or guideline-blocked post answers with the blob but
     * no item inside it. The status flags say which, so the queue can name the
     * real reason instead of guessing.
     *
     * @param  ?array<string, mixed>  $detail
     */
    private function failure(?array $detail, string $url): GrabFailed
    {
        $code = $detail === null ? 0 : (int) ($detail['statusCode'] ?? 0);
        $message = $detail === null ? '' : $this->text($detail['statusMsg'] ?? '');
        $text = strtolower($message.' '.$url);

        if (in_array($code, [10202, 10204], true) || str_contains($text, 'private') || str_contains($text, 'only visible')) {
            return GrabFailed::privatePost();
        }

        if ($code === 10201 || str_contains($text, 'not found') || str_contains($text, 'removed') || str_contains($text, 'unavailable')) {
            return GrabFailed::removed();
        }

        return GrabFailed::noVideo(
            'No downloadable post was found at this address.',
            $message !== '' ? $message : 'Paste the link of the video itself, not a profile, sound or effect page.',
        );
    }

    /**
     * Every address one field offers.
     *
     * The same file is stated as a bare string in the rehydration blob, as a
     * bare list in the legacy one, and as a `PlayAddr` node carrying a `UrlList`
     * in the ladder — all three describe the same video, on different edges.
     *
     * @return list<string>
     */
    private function urlsOf(mixed $value): array
    {
        if (is_string($value)) {
            return $value === '' ? [] : [$value];
        }

        if (! is_array($value)) {
            return [];
        }

        $list = $value['UrlList'] ?? null;

        if (is_array($list)) {
            $urls = array_values(array_filter(
                $list,
                static fn (mixed $url): bool => is_string($url) && $url !== '',
            ));

            if ($urls !== []) {
                return $urls;
            }
        }

        $uri = $value['Uri'] ?? null;

        if (is_string($uri) && $uri !== '') {
            return [$uri];
        }

        return array_values(array_filter(
            $value,
            static fn (mixed $url): bool => is_string($url) && $url !== '',
        ));
    }
}
