<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Sources;

use App\Modules\GrabIT\Contracts\ResolvedLink;
use App\Modules\GrabIT\Exceptions\GrabFailed;
use App\Modules\GrabIT\Support\GrabHttp;
use App\Modules\GrabIT\Support\Uris;
use Generator;
use Illuminate\Support\Facades\Cache;

/*
 * YouTube, read the way the app on a phone reads it.
 *
 * The website now hands its stream URLs out only to a client that can prove it
 * ran a JavaScript challenge, and a server has no JavaScript to run. The
 * endpoints the official Android client uses are the same library of files and
 * answer a plain request, so those are the ones asked here. The cost of that
 * choice is honest and is what the UI says out loud: the ladder is the
 * progressive, sound-already-inside-it files that client is given — up to 720p
 * in practice — and not the DASH-only 4K the desktop player assembles with a
 * second connection and a muxer this platform does not ship.
 *
 * A stream URL from YouTube is signed and expires within hours. That is why the
 * queue keeps the watch address rather than the bytes address, and asks again
 * when a grab is resumed late.
 */
final class YoutubeSource extends PlatformSource
{
    protected string $setting = 'youtube';

    /**
     * @var list<string>
     */
    protected array $domains = [
        'youtube.com',
        'youtu.be',
        'music.youtube.com',
        'gaming.youtube.com',
    ];

    private const PLAYER = 'https://www.youtube.com/youtubei/v1/player';

    private const SEARCH = 'https://www.youtube.com/youtubei/v1/search';

    private const BROWSE = 'https://www.youtube.com/youtubei/v1/browse';

    /**
     * Defaults only. Google rotates these without notice, so the version and the
     * key that ships inside the Android app live in `config/grabit.php` and an
     * operator can move them the day a resolver starts answering empty.
     */
    private const FALLBACK_VERSION = '19.09.37';

    private const FALLBACK_KEY = 'AIzaSyA8eiZmM1FaDVjRy-df2KTyQ_vz_yYM39w';

    public function __construct(GrabHttp $http, Probe $probe)
    {
        parent::__construct($http, $probe);

        // YouTube's CDN answers this identity, and only this one, with plain
        // stream URLs. The byte request carries it as well as the API call so
        // the file and the answer about the file came from one client.
        $this->userAgent = $this->clientUserAgent();
    }

    private function version(): string
    {
        $value = trim((string) config('grabit.sources.youtube_client_version', self::FALLBACK_VERSION));

        return $value === '' ? self::FALLBACK_VERSION : $value;
    }

    private function apiKey(): string
    {
        $value = trim((string) config('grabit.sources.youtube_api_key', self::FALLBACK_KEY));

        return $value === '' ? self::FALLBACK_KEY : $value;
    }

    private function clientUserAgent(): string
    {
        return 'com.google.android.youtube/'.$this->version().' (Linux; U; Android 11) gzip';
    }

    public function resolver(): string
    {
        return 'youtube';
    }

    public function displayName(): string
    {
        return 'YouTube';
    }

    public function owns(string $url, string $host): bool
    {
        // A channel, a search page or an upload playlist has no single file to
        // take, so those pastes are left to the resolvers that can name one.
        return parent::owns($url, $host)
            && ($this->videoId($url) !== '' || $this->playlistId($url) !== '');
    }

    public function resolve(string $url, string $quality = '', string $mode = 'file'): ResolvedLink
    {
        $id = $this->videoId($url);

        if ($id === '') {
            $list = $this->playlistId($url);

            return $list === ''
                ? throw GrabFailed::unsupported(
                    'That YouTube address is not a video, a short or a playlist.',
                    'A channel or a search page has no single file to take.',
                )
                : $this->playlist($list, $url);
        }

        $watch = 'https://www.youtube.com/watch?v='.$id;
        $player = $this->player($id);
        $formats = $this->usable($player['streamingData']['formats'] ?? null);

        if ($formats === []) {
            if ($this->isLive($player)) {
                throw GrabFailed::liveUnsupported();
            }

            throw GrabFailed::noStreams(
                'YouTube only publishes this video behind a check a server cannot answer.',
                'Some videos — age-gated, licensed, or live — are never given as a plain file.',
            );
        }

        if ($mode === 'audio') {
            return $this->audio($player, $watch, $id);
        }

        $chosen = $this->pickFormat($formats, $quality);
        $bytes = (string) $chosen['url'];

        if ($bytes === '') {
            throw GrabFailed::noStreams('YouTube offered that track without a place to fetch it from.');
        }

        $details = is_array($player['videoDetails'] ?? null) ? $player['videoDetails'] : [];

        return ResolvedLink::make([
            'kind' => ResolvedLink::KIND_MEDIA,
            'sourceUrl' => $watch,
            'resolver' => $this->resolver(),
            'url' => $bytes,
            'webpageUrl' => $watch,
            'host' => 'youtube.com',
            'title' => $this->text($details['title'] ?? '') ?: $id,
            'uploader' => $this->text($details['author'] ?? ''),
            'durationSeconds' => (int) ($this->intOf($details['lengthSeconds'] ?? null) ?? 0),
            'viewCount' => (int) ($this->intOf($details['viewCount'] ?? null) ?? 0),
            'publishedAt' => $this->dateOf($player),
            'description' => $this->text($details['shortDescription'] ?? ''),
            'isLive' => $this->isLive($player),
            'thumbnailUrl' => $this->thumbnail($details),
            'qualities' => $this->ladder($formats),
            'file' => [
                'url' => $bytes,
                'ext' => $this->containerOf((string) ($chosen['mime'] ?? '')),
                'bytes' => $this->intOf($chosen['contentLength'] ?? null),
                'itag' => (string) ($chosen['itag'] ?? ''),
                'ranges' => true,
            ],
            'meta' => [
                'pick' => (string) ($chosen['itag'] ?? ''),
                'headers' => $this->headers($watch),
                'expires_at' => $this->expiresAt($player),
                'mirrors' => [$bytes],
            ],
        ]);
    }

    // ── search ──────────────────────────────────────────────────────────────

    /**
     * Search results, cached.
     *
     * The reference app shows a member the top of the list and lets them pick;
     * the same twelve answers are worth holding for a few minutes, both because
     * a person taps back into the same search and because Google counts these
     * calls.
     *
     * @return list<array<string, mixed>>
     */
    public function search(string $query, int $limit = 10): array
    {
        $wanted = trim($query);

        if ($wanted === '') {
            return [];
        }

        $key = 'grabit:yt:search:'.md5(mb_strtolower($wanted));
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return $cached;
        }

        $body = $this->ask(self::SEARCH, [
            'context' => $this->context(),
            'query' => $wanted,
        ]);

        $rows = [];

        foreach ($this->walk($body, 'videoRenderer') as $node) {
            $id = $this->text($node['videoId'] ?? '');

            if ($id === '') {
                continue;
            }

            $rows[] = [
                'id' => $id,
                'url' => 'https://www.youtube.com/watch?v='.$id,
                'title' => $this->headline($node['title'] ?? null),
                'uploader' => $this->headline($node['ownerText'] ?? $node['longBylineText'] ?? null),
                'thumbnail' => $this->best($node['thumbnail']['resolutions'] ?? null),
                'duration' => $this->text($node['lengthText']['simpleText'] ?? ''),
                'views' => $this->text($node['viewCountText']['simpleText'] ?? ''),
                'live' => isset($node['thumbnailOverlays']),
            ];

            if (count($rows) >= max(1, $limit)) {
                break;
            }
        }

        Cache::put($key, $rows, (int) config('grabit.sources.search_cache_seconds', 300));

        return $rows;
    }

    /**
     * A playlist as the queue sees it: one row per video, capped, because a
     * thousand-entry list is not a download someone asked for at once.
     */
    private function playlist(string $list, string $url): ResolvedLink
    {
        $body = $this->ask(self::BROWSE, [
            'context' => $this->context(),
            'browseId' => 'VL'.$list,
        ]);

        $cap = max(1, (int) config('grabit.sources.max_playlist_entries', 50));
        $entries = [];

        foreach ($this->walk($body, 'playlistVideoRenderer') as $node) {
            $id = $this->text($node['videoId'] ?? '');

            if ($id === '') {
                continue;
            }

            $entries[] = [
                'id' => $id,
                'url' => 'https://www.youtube.com/watch?v='.$id,
                'title' => $this->headline($node['title'] ?? null) ?: $id,
                'duration' => $this->secondsOf($node['lengthSeconds'] ?? null),
                'thumbnail' => $this->best($node['thumbnail']['resolutions'] ?? null),
                'index' => count($entries) + 1,
            ];

            if (count($entries) >= $cap) {
                break;
            }
        }

        if ($entries === []) {
            throw GrabFailed::noVideo(
                'This playlist has no videos a plain request can see.',
                'A private or region-locked list answers with nothing in it.',
            );
        }

        $watch = $url;

        return ResolvedLink::make([
            'kind' => ResolvedLink::KIND_PLAYLIST,
            'sourceUrl' => $watch,
            'resolver' => $this->resolver(),
            'url' => $watch,
            'webpageUrl' => $watch,
            'host' => 'youtube.com',
            'title' => $this->playlistTitle($body, $list),
            'uploader' => $this->headline($body['header']['playlistHeaderRenderer']['creatorText'] ?? null),
            'thumbnailUrl' => $this->best($entries[0]['thumbnail'] ?? null),
            'qualities' => [],
            'entries' => $entries,
            'meta' => ['count' => count($entries)],
        ]);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function playlistTitle(array $body, string $list): string
    {
        foreach (['playlistHeaderRenderer', 'editableDetailsHeaderRenderer'] as $node) {
            $title = $this->headline($body['header'][$node]['title'] ?? null);

            if ($title !== '') {
                return $title;
            }
        }

        return 'YouTube playlist '.$list;
    }

    // ── player ──────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function player(string $id): array
    {
        return $this->ask(self::PLAYER, [
            'context' => $this->context(),
            'videoId' => $id,
            'contentCheckOk' => true,
            'racyCheckOk' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function ask(string $endpoint, array $body): array
    {
        $answer = $this->http->post($endpoint, $body, $this->headers('https://www.youtube.com/', [
            'X-YouTube-Api-Key' => $this->apiKey(),
            'X-YouTube-Client' => 'ANDROID',
            'X-YouTube-Client-Name' => '5',
            'X-YouTube-Client-Version' => $this->version(),
        ]));

        $status = is_array($answer['playabilityStatus'] ?? null) ? $answer['playabilityStatus'] : [];
        $state = strtoupper($this->text($status['status'] ?? ''));
        $reason = $this->text($status['reason'] ?? '');

        if ($state === 'LOGIN_REQUIRED') {
            throw GrabFailed::privatePost();
        }

        if (in_array($state, ['AGE_CHECK_REQUIRED', 'CONTENT_CHECK_REQUIRED', 'SURVEY_REQUIRED'], true)) {
            throw GrabFailed::unavailable(
                'YouTube asks for a signed-in, grown-up client before it shows this video.',
                $reason !== '' ? $reason : 'Watch it signed in, or grab a video that is open to everyone.',
            );
        }

        if (in_array($state, ['UNPLAYABLE', 'ERROR'], true)) {
            throw GrabFailed::unavailable(
                'YouTube will not play this video.',
                $reason !== '' ? $reason : null,
            );
        }

        if (in_array($state, ['LIVE_STREAM_OFFLINE', 'LIVE_STREAM'], true)) {
            throw GrabFailed::liveUnsupported();
        }

        return $answer;
    }

    /**
     * @return array<string, mixed>
     */
    private function context(): array
    {
        return [
            'client' => [
                'clientName' => 'ANDROID',
                'clientVersion' => $this->version(),
                'androidSdkVersion' => 30,
                'userAgent' => $this->clientUserAgent(),
                'hl' => 'en',
                'gl' => 'US',
            ],
        ];
    }

    /**
     * The formats that can actually be pulled: a plain URL, a video height, and
     * sound inside the file.
     *
     * A track whose only address is `signatureCipher` is the one behind the
     * JavaScript check, and nothing here can solve it; a video-only DASH track
     * would need a second file muxed into it, which is the other thing this
     * platform does not do. Both are dropped rather than promised.
     *
     * @return list<array<string, mixed>>
     */
    private function usable(mixed $raw): array
    {
        $rows = [];

        foreach (is_array($raw) ? $raw : [] as $format) {
            if (! is_array($format)) {
                continue;
            }

            $url = $this->text($format['url'] ?? '');
            $mime = $this->text($format['mimeType'] ?? '');
            $height = $this->intOf($format['height'] ?? null);

            if ($url === '' || $height === null || $height <= 0) {
                continue;
            }

            if (! str_starts_with($mime, 'video/') && ! str_contains($mime, 'codecs="avc')) {
                continue;
            }

            $itag = (int) ($format['itag'] ?? 0);
            $label = $this->text($format['qualityLabel'] ?? '') ?: $height.'p';
            $rows[$itag] = [
                'itag' => $itag,
                'url' => $url,
                'mime' => $mime,
                'height' => $height,
                'label' => $label,
                'contentLength' => $this->intOf($format['contentLength'] ?? null),
                'bitrate' => $this->intOf($format['bitrate'] ?? null),
            ];
        }

        usort($rows, static fn (array $a, array $b): int => $b['height'] <=> $a['height']);

        return array_values($rows);
    }

    /**
     * @param  list<array<string, mixed>>  $formats
     * @return array<string, mixed>
     */
    private function pickFormat(array $formats, string $quality): array
    {
        if ($quality !== '') {
            foreach ($formats as $format) {
                if ((string) $format['itag'] === $quality) {
                    return $format;
                }
            }

            $wanted = (int) $quality;

            if ($wanted > 0) {
                foreach ($formats as $format) {
                    if ((int) $format['height'] <= $wanted) {
                        return $format;
                    }
                }
            }
        }

        return $formats[0];
    }

    /**
     * @param  list<array<string, mixed>>  $formats
     * @return list<array<string, mixed>>
     */
    private function ladder(array $formats): array
    {
        $rows = [];

        foreach ($formats as $format) {
            $rows[] = $this->quality(
                (string) $format['itag'],
                (string) $format['label'],
                $format['contentLength'],
                $this->containerOf((string) $format['mime']),
            );
        }

        return $rows;
    }

    /**
     * The sound on its own, when the member asked for a song rather than a
     * video. Only the AAC in an MP4 is offered: a phone files that into a music
     * app as it is, while the opus a DASH track carries would have to be
     * re-encoded first, and Atutu ships no encoder.
     *
     * @param  array<string, mixed>  $player
     */
    private function audio(array $player, string $watch, string $id): ResolvedLink
    {
        $best = null;

        foreach (is_array($player['streamingData']['adaptiveFormats'] ?? null) ? $player['streamingData']['adaptiveFormats'] : [] as $format) {
            if (! is_array($format)) {
                continue;
            }

            $mime = $this->text($format['mimeType'] ?? '');
            $url = $this->text($format['url'] ?? '');

            if (! str_starts_with($mime, 'audio/mp4') || $url === '') {
                continue;
            }

            $bitrate = (int) ($this->intOf($format['bitrate'] ?? null) ?? 0);

            if ($best === null || $bitrate > (int) $best['bitrate']) {
                $best = [
                    'url' => $url,
                    'itag' => (int) ($format['itag'] ?? 0),
                    'bitrate' => $bitrate,
                    'bytes' => $this->intOf($format['contentLength'] ?? null),
                ];
            }
        }

        if ($best === null) {
            throw GrabFailed::audioUnsupported();
        }

        $details = is_array($player['videoDetails'] ?? null) ? $player['videoDetails'] : [];

        return ResolvedLink::make([
            'kind' => ResolvedLink::KIND_MEDIA,
            'sourceUrl' => $watch,
            'resolver' => $this->resolver(),
            'url' => $best['url'],
            'webpageUrl' => $watch,
            'host' => 'youtube.com',
            'title' => $this->text($details['title'] ?? '') ?: $id,
            'uploader' => $this->text($details['author'] ?? ''),
            'durationSeconds' => (int) ($this->intOf($details['lengthSeconds'] ?? null) ?? 0),
            'viewCount' => (int) ($this->intOf($details['viewCount'] ?? null) ?? 0),
            'publishedAt' => $this->dateOf($player),
            'thumbnailUrl' => $this->thumbnail($details),
            'audio' => [
                'url' => $best['url'],
                'format' => 'm4a',
                'bitrate' => $best['bitrate'] > 0 ? (string) intdiv($best['bitrate'], 1000) : '',
                'bytes' => $best['bytes'],
            ],
            'file' => ['url' => $best['url'], 'ext' => 'm4a', 'bytes' => $best['bytes'], 'itag' => (string) $best['itag'], 'ranges' => true],
            'meta' => [
                'pick' => (string) $best['itag'],
                'headers' => $this->headers($watch),
                'expires_at' => $this->expiresAt($player),
            ],
        ]);
    }

    private function containerOf(string $mime): string
    {
        return str_contains($mime, 'webm') ? 'webm' : 'mp4';
    }

    /**
     * @param  array<string, mixed>  $player
     */
    private function isLive(array $player): bool
    {
        $details = $player['videoDetails'] ?? null;

        return is_array($details) && (bool) ($details['isLiveContent'] ?? false);
    }

    /**
     * The instant the handed-out addresses stop working, so a resume asks for
     * new ones instead of starting a transfer a CDN is about to refuse.
     *
     * @param  array<string, mixed>  $player
     */
    private function expiresAt(array $player): ?string
    {
        $seconds = $this->intOf($player['streamingData']['expiresInSeconds'] ?? null);

        if ($seconds === null) {
            return null;
        }

        $stamp = $seconds > 1000000000 ? $seconds : time() + $seconds;

        return date('Y-m-d H:i:s', $stamp);
    }

    /**
     * @param  array<string, mixed>  $player
     */
    private function dateOf(array $player): ?string
    {
        $micro = $player['microformat']['playerMicroformatRenderer'] ?? null;

        if (! is_array($micro)) {
            return null;
        }

        foreach (['publishDate', 'uploadDate'] as $key) {
            $value = $this->text($micro[$key] ?? '');

            if (preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1) {
                return substr($value, 0, 10);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function thumbnail(array $details): string
    {
        $best = $this->best($details['thumbnail']['thumbnails'] ?? null);

        if ($best !== '') {
            return $best;
        }

        $id = $this->text($details['videoId'] ?? '');

        return $id === '' ? '' : 'https://i.ytimg.com/vi/'.$id.'/hqdefault.jpg';
    }

    // ── shared readings ─────────────────────────────────────────────────────

    private function videoId(string $url): string
    {
        $query = Uris::params($url);
        $candidate = (string) ($query['v'] ?? '');

        if ($candidate === '' && str_starts_with(strtolower(Uris::hostOf($url)), 'youtu.be')) {
            $candidate = (string) (Uris::segments($url)[0] ?? '');
        }

        if ($candidate === '' && preg_match('#/(?:shorts|embed|live|v)/([\w-]{11})#', (string) parse_url($url, PHP_URL_PATH), $match) === 1) {
            $candidate = $match[1];
        }

        return preg_match('/^[A-Za-z0-9_-]{11}$/', $candidate) === 1 ? $candidate : '';
    }

    private function playlistId(string $url): string
    {
        $list = (string) (Uris::params($url)['list'] ?? '');
        $path = implode('/', Uris::segments($url));

        if ($this->videoId($url) !== '' && ! str_contains(strtolower($path), 'playlist')) {
            // A watch page that happens to carry a `list=` is one video, not a
            // request to queue the whole mix.
            return '';
        }

        return preg_match('/^(?:RD|OL|PL|UU|FL|LP)[A-Za-z0-9_-]{10,}$/', $list) === 1 ? $list : '';
    }

    /**
     * Every value filed under one key, however deeply the endpoint nests it.
     *
     * The mobile responses arrive as a tree of renderer nodes that shifts shape
     * between releases; a grab that depends on the exact depth of a title breaks
     * on the first Tuesday Google does a refactor, so the keys are searched for
     * instead of the paths.
     *
     * @return Generator<int, array<string, mixed>>
     */
    private function walk(mixed $node, string $key): Generator
    {
        if (! is_array($node)) {
            return;
        }

        foreach ($node as $name => $value) {
            if ((string) $name === $key && is_array($value)) {
                yield $value;
            }

            if (is_array($value)) {
                yield from $this->walk($value, $key);
            }
        }
    }

    /**
     * A text node in the shape the endpoint writes it: runs, or one string.
     */
    private function headline(mixed $node): string
    {
        if (is_string($node)) {
            return trim($node);
        }

        if (! is_array($node)) {
            return '';
        }

        $runs = $this->maps(is_array($node['runs'] ?? null) ? $node['runs'] : []);

        if ($runs !== []) {
            return trim(implode('', array_map(static fn (array $run): string => (string) ($run['text'] ?? ''), $runs)));
        }

        foreach (['simpleText', 'text'] as $key) {
            if (isset($node[$key]) && is_string($node[$key])) {
                return trim($node[$key]);
            }
        }

        foreach ($this->walk($node, 'simpleText') as $text) {
            $value = $this->text($text);

            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    /**
     * The largest picture a list of resolutions offers.
     */
    private function best(mixed $raw): string
    {
        $rows = is_array($raw) ? $raw : [];
        $width = -1;
        $found = '';

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $url = $this->text($row['url'] ?? $row);

            if (! str_starts_with($url, 'https://')) {
                continue;
            }

            $pixels = (int) ($row['width'] ?? 0) * (int) ($row['height'] ?? 0);

            if ($pixels > $width) {
                $width = $pixels;
                $found = $url;
            }
        }

        return $found;
    }

    private function secondsOf(mixed $value): ?int
    {
        $seconds = $this->intOf($value);

        return $seconds === null || $seconds <= 0 ? null : $seconds;
    }
}
