<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Sources;

use App\Modules\GrabIT\Contracts\ResolvedLink;
use App\Modules\GrabIT\Contracts\Source;
use App\Modules\GrabIT\Exceptions\GrabFailed;
use App\Modules\GrabIT\Support\GrabHttp;
use App\Modules\GrabIT\Support\LinkKind;
use App\Modules\GrabIT\Support\Uris;

/*
 * Reading a page for the file it is hiding.
 *
 * This is the weakest thing in the module and it is off by default for that
 * reason: a page that names a video in a `og:video` tag is offering it, a page
 * that loads one through a script is not, and the difference is invisible from
 * the outside. What it does find is useful — government circulars behind a news
 * page, a shop's PDF catalogue, a camera-ready image someone forgot to link.
 *
 * A candidate is only a candidate until the probe agrees it is a file, so the
 * guess costs one cheap HEAD rather than a queue row.
 */
final class MediaSniffer implements Source
{
    /**
     * Meta properties that name a file, best offer first.
     *
     * @var list<string>
     */
    private const MEDIA_PROPERTIES = [
        'og:video:url',
        'og:video:secure_url',
        'og:video',
        'twitter:player:stream',
        'og:audio:url',
        'og:audio:secure_url',
        'og:audio',
    ];

    /**
     * @var list<string>
     */
    private const IMAGE_PROPERTIES = ['og:image:secure_url', 'og:image:url', 'og:image', 'twitter:image:src', 'twitter:image'];

    private const MAX_TRIES = 4;

    public function __construct(
        private readonly GrabHttp $http,
        private readonly Probe $probe,
    ) {}

    public function resolver(): string
    {
        return 'sniff';
    }

    public function displayName(): string
    {
        return 'Media found inside a page';
    }

    public function enabled(): bool
    {
        return (bool) config('grabit.sources.sniff', false);
    }

    public function hosts(): array
    {
        // No host list: this source takes whatever the platform resolvers left,
        // which is why the registry tries it second-to-last.
        return [];
    }

    public function owns(string $url, string $host): bool
    {
        return $this->enabled() && Uris::extensionOfUrl($url) === '';
    }

    /**
     * A page names one file per property, so `$quality` is not a choice to make
     * here. `$mode` of `audio` narrows the candidates to the addresses that are
     * already sound: this engine copies bytes, it does not convert them.
     */
    public function resolve(string $url, string $quality = '', string $mode = 'file'): ResolvedLink
    {
        if (! $this->enabled()) {
            throw GrabFailed::turnedOff('Page sniffing');
        }

        $page = $this->http->page($url);
        $base = $page['final'];
        $refer = ['Referer' => $base];
        $metas = $this->metas($page['body'], $base);
        $candidates = $this->candidates($page['body'], $base, $metas);

        if ($candidates === []) {
            throw GrabFailed::noStreams(
                'No downloadable file was found on that page.',
                'The page may load its media with script. Try the file link itself.',
            );
        }

        if ($mode === 'audio') {
            $sound = array_values(array_filter(
                $candidates,
                static fn (string $candidate): bool => LinkKind::keyOfStored($candidate, Uris::extensionOfUrl($candidate)) === 'audio',
            ));

            if ($sound === []) {
                throw GrabFailed::audioUnsupported();
            }

            $candidates = $sound;
        }

        $error = null;

        foreach (array_slice($candidates, 0, self::MAX_TRIES) as $candidate) {
            try {
                $file = $this->probe->file($candidate, '', $refer);
            } catch (GrabFailed $exception) {
                $error = $exception;

                continue;
            }

            return ResolvedLink::make([
                'kind' => ResolvedLink::KIND_FILE,
                'sourceUrl' => $base,
                'webpageUrl' => $base,
                'url' => $file['url'],
                'resolver' => $this->resolver(),
                'host' => Uris::hostOf($base),
                'title' => $this->titleOf($page['body'], $base, $metas),
                'thumbnailUrl' => $this->firstOf($metas, self::IMAGE_PROPERTIES),
                'file' => $file,
                'meta' => ['headers' => $refer, 'source' => 'sniff', 'found' => $candidate],
            ]);
        }

        throw $error ?? GrabFailed::noStreams('That page named a file, but the file would not answer.');
    }

    /**
     * Candidate addresses in the order a member would want them: video, then
     * audio, then the picture the page was drawn around, then a file the page
     * actually links to.
     *
     * @param  array<string, string>  $metas
     * @return list<string>
     */
    private function candidates(string $html, string $base, array $metas): array
    {
        $list = [];

        foreach (self::MEDIA_PROPERTIES as $property) {
            if (($metas[$property] ?? '') !== '') {
                $list[] = $metas[$property];
            }
        }

        foreach ($this->tagged($html, ['video', 'audio', 'source'], $base) as $found) {
            $list[] = $found;
        }

        foreach (self::IMAGE_PROPERTIES as $property) {
            if (($metas[$property] ?? '') !== '') {
                $list[] = $metas[$property];
            }
        }

        foreach ($this->linkedFiles($html, $base) as $found) {
            $list[] = $found;
        }

        $unique = [];

        foreach ($list as $candidate) {
            if ($candidate !== '' && ! in_array($candidate, $unique, true)) {
                $unique[] = $candidate;
            }
        }

        return $unique;
    }

    /**
     * Both orders of attribute, because a page generator writes either.
     *
     * @return array<string, string>
     */
    private function metas(string $html, string $base): array
    {
        $rows = [];

        $patterns = [
            '#<meta\s+[^>]*?(?:property|name)\s*=\s*(["\'])([^"\'\s]+)\1[^>]*?content\s*=\s*(["\'])(.*?)\3#is',
            '#<meta\s+[^>]*?content\s*=\s*(["\'])(.*?)\1[^>]*?(?:property|name)\s*=\s*(["\'])([^"\'\s]+)\3#is',
        ];

        foreach ($patterns as $index => $pattern) {
            if (preg_match_all($pattern, $html, $matches, PREG_SET_ORDER) === false) {
                continue;
            }

            foreach ($matches as $match) {
                $key = strtolower($index === 0 ? $match[2] : $match[4]);
                $value = html_entity_decode($index === 0 ? $match[4] : $match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');

                if ($value === '' || ($rows[$key] ?? '') !== '') {
                    continue;
                }

                $absolute = $this->absolute($value, $base);

                if ($absolute !== '') {
                    $rows[$key] = $absolute;
                }
            }
        }

        return $rows;
    }

    /**
     * The `src` of a media element and the `src` of a `<source>` child.
     *
     * @param  list<string>  $tags
     * @return list<string>
     */
    private function tagged(string $html, array $tags, string $base): array
    {
        $found = [];

        foreach ($tags as $tag) {
            if (preg_match_all('#<'.$tag.'\b[^>]*\ssrc\s*=\s*(["\'])(.*?)\1#is', $html, $matches) === false) {
                continue;
            }

            foreach ($matches[2] as $raw) {
                $absolute = $this->absolute(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $base);

                if ($absolute !== '') {
                    $found[] = $absolute;
                }
            }
        }

        return $found;
    }

    /**
     * Plain links to files — the honest case, and the one that keeps working
     * when a site has no meta tags at all.
     *
     * @return list<string>
     */
    private function linkedFiles(string $html, string $base): array
    {
        $allowed = Uris::allowedExtensions();
        $found = [];

        if (preg_match_all('#<a\b[^>]*\shref\s*=\s*(["\'])(.*?)\1#is', $html, $matches) === false) {
            return $found;
        }

        foreach ($matches[2] as $raw) {
            $value = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');

            if (! str_starts_with(strtolower($value), 'javascript:') && ! str_starts_with($value, '#')) {
                $absolute = $this->absolute($value, $base);

                if ($absolute !== '' && in_array(Uris::extensionOfUrl($absolute), $allowed, true)) {
                    $found[] = $absolute;
                }
            }
        }

        return $found;
    }

    /**
     * @param  array<string, string>  $metas
     */
    private function titleOf(string $html, string $base, array $metas): string
    {
        $title = $metas['og:title'] ?? '';

        if ($title === '' && preg_match('#<title[^>]*>(.*?)</title>#is', $html, $match) === 1) {
            $title = trim(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        return mb_substr($title !== '' ? $title : Uris::hostOf($base), 0, 200);
    }

    /**
     * @param  array<string, string>  $metas
     * @param  list<string>  $properties
     */
    private function firstOf(array $metas, array $properties): string
    {
        foreach ($properties as $property) {
            if (($metas[$property] ?? '') !== '') {
                return $metas[$property];
            }
        }

        return '';
    }

    /**
     * A relative path in a meta tag is still an offer, so it is made absolute
     * against the page that carried it — except a scheme-relative address,
     * which belongs to whatever scheme the page itself was read over.
     */
    private function absolute(string $value, string $base): string
    {
        $value = trim($value);

        if ($value === '') {
            return '';
        }

        if (preg_match('#^https?://#i', $value) === 1) {
            return $value;
        }

        try {
            if (str_starts_with($value, '//')) {
                $scheme = (string) parse_url($base, PHP_URL_SCHEME);

                return ($scheme === 'http' ? 'http:' : 'https:').$value;
            }

            return Uris::follow($value, $base);
        } catch (GrabFailed) {
            return '';
        }
    }
}
