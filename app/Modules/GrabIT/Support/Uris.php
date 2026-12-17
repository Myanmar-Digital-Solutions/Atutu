<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Support;

use App\Modules\GrabIT\Exceptions\GrabFailed;

/*
 * Every address the module touches goes through here twice: once as text a
 * member typed, and once as the host a socket is about to open.
 *
 * A downloader is an SSRF request wearing a feature. The member supplies the
 * URL, so the shape of the checks is fixed: only http and https, no
 * credentials, only the ports a browser would use, no literal private or
 * reserved address, and the name has to resolve to something public too. Then
 * the answer is pinned: the request is sent to the address that was checked
 * rather than resolved again, because a name that answers 93.184.216.34 to the
 * validator and 127.0.0.1 to the socket is not a race, it is a script.
 *
 * One honest limit: with an outbound proxy configured, this process never
 * resolves the name itself — the proxy does. The literal-address and
 * blocked-host rules still run, and the proxy is an operator setting, not
 * something a member can ask for.
 */
final class Uris
{
    public const MAX_LENGTH = 1024;

    private const ALLOWED_PORTS = [80, 443, 8080, 8443];

    /**
     * Names that cannot be public no matter what the resolver says, because
     * they only mean something inside a network this app should not be reading.
     *
     * @var list<string>
     */
    private const BLOCKED_SUFFIXES = [
        '.local', '.localhost', '.internal', '.intranet', '.lan', '.home',
        '.localdomain', '.cloudnet', '.compute.internal', '.ec2.internal',
    ];

    /**
     * Content types that name a file this platform is willing to hold. A type
     * outside this list is refused whatever the link is called, because a page
     * somebody saved is not a document and an HTML error is not a PDF.
     *
     * @var array<string, string>
     */
    private const TYPE_EXTENSIONS = [
        'application/pdf' => 'pdf',
        'application/epub+zip' => 'epub',
        'application/zip' => 'zip',
        'application/x-zip-compressed' => 'zip',
        'application/vnd.android.package-archive' => 'apk',
        'application/x-apple-diskimage' => 'dmg',
        'application/x-7z-compressed' => '7z',
        'application/gzip' => 'gz',
        'application/x-tar' => 'tar',
        'video/mp4' => 'mp4',
        'video/quicktime' => 'mov',
        'video/webm' => 'webm',
        'video/x-matroska' => 'mkv',
        'audio/mpeg' => 'mp3',
        'audio/mp4' => 'm4a',
        'audio/aac' => 'aac',
        'audio/ogg' => 'ogg',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    /**
     * @return array{scheme: string, host: string, port: int, path: string, query: string}
     */
    public static function parse(string $url): array
    {
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw GrabFailed::unsafe('That address cannot be read. Please paste the full link.');
        }

        $scheme = strtolower((string) $parts['scheme']);
        $host = trim(strtolower((string) $parts['host']), '[]');
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        if ($host === '') {
            throw GrabFailed::unsafe('That address has no host to connect to.');
        }

        return [
            'scheme' => $scheme,
            'host' => $host,
            'port' => $port,
            'path' => (string) ($parts['path'] ?? '/'),
            'query' => (string) ($parts['query'] ?? ''),
        ];
    }

    public static function host(string $url): string
    {
        return self::parse($url)['host'];
    }

    /**
     * The host of a link that was already checked, or of a thumbnail somebody
     * else is going to fetch. It never throws, because a display string is not
     * worth failing a grab over.
     */
    public static function hostOf(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) ? strtolower(trim($host, '[]')) : '';
    }

    /**
     * The path of a link split into its segments, decoded.
     *
     * A resolver reads an id out of `/NASA/status/123` or `@handle/video/123`,
     * and a link that cannot be split is simply a link with no segments in it —
     * not a crash, because the resolver then says so in words.
     *
     * @return list<string>
     */
    public static function segments(string $url): array
    {
        $path = parse_url($url, PHP_URL_PATH);
        $path = is_string($path) ? rawurldecode($path) : '';

        return array_values(array_filter(
            explode('/', $path),
            static fn (string $part): bool => $part !== '',
        ));
    }

    /**
     * The query of a link split into single-valued parameters.
     *
     * @return array<string, string>
     */
    public static function params(string $url): array
    {
        $query = parse_url($url, PHP_URL_QUERY);

        if (! is_string($query) || $query === '') {
            return [];
        }

        $parsed = [];
        parse_str($query, $parsed);
        $params = [];

        foreach ($parsed as $key => $value) {
            $params[(string) $key] = is_array($value) ? '' : (string) $value;
        }

        return $params;
    }

    /**
     * Turns what a member pasted into something a socket can be aimed at.
     *
     * A bare `youtube.com/watch?v=…` is a link they meant, so the scheme is
     * added; a paste wrapped in quotes or angle brackets by a chat app is
     * trimmed; anything with a space left inside it was never one address.
     */
    public static function normalize(string $text): string
    {
        $value = trim(str_replace(["\u{00a0}", "\t", "\r", "\n"], ' ', $text));
        $value = trim($value, " \t\n\r\0\x0B<>\"'`[]()");

        if ($value === '') {
            throw GrabFailed::emptyLink();
        }

        // Strip the tracking junk a share sheet hangs on the end, because a
        // member pasting from WhatsApp is pasting a link with a tail on it.
        $hasScheme = preg_match('#^[a-z][a-z0-9+.-]*://#i', $value) === 1;

        if (! $hasScheme) {
            // Any other scheme is a thing this service must not open: file,
            // ftp, data, jar, phar, gopher.
            if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $value) === 1) {
                throw GrabFailed::unsafe('Only web links (http or https) can be grabbed.');
            }

            $value = 'https://'.$value;
        }

        if (mb_strlen($value) > self::MAX_LENGTH) {
            throw GrabFailed::unsafe('That link is too long to open. Please use a shorter link.');
        }

        if (preg_match('/[\s{}|\\\\^`\x22\x27]/u', $value) === 1) {
            throw GrabFailed::unsafe('That address has a space or a character a link cannot carry.');
        }

        $parts = self::parse($value);

        if (! in_array($parts['scheme'], ['http', 'https'], true)) {
            throw GrabFailed::unsafe('Only web links (http or https) can be grabbed.');
        }

        return self::build($parts['scheme'], $parts['host'], $parts['port'], $parts['path'], $parts['query']);
    }

    /**
     * Rebuilds an address without losing the bracket an IPv6 host needs.
     */
    public static function build(string $scheme, string $host, int $port, string $path, string $query = ''): string
    {
        $authority = str_contains($host, ':') ? '['.$host.']' : $host;
        $default = $scheme === 'https' ? 443 : 80;

        if ($port !== $default) {
            $authority .= ':'.$port;
        }

        return $scheme.'://'.$authority.($path === '' ? '/' : $path).($query === '' ? '' : '?'.$query);
    }

    /**
     * Makes an address absolute against the one we were told, which is how a
     * redirect that only names a path stays on the host it came from.
     */
    public static function follow(string $target, string $from): string
    {
        $target = trim($target);

        if ($target === '') {
            throw GrabFailed::unsafe('That link pointed at nothing.');
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $target) === 1) {
            return $target;
        }

        $parts = self::parse($from);

        if (str_starts_with($target, '//')) {
            return self::build($parts['scheme'], trim(explode('?', substr($target, 2), 2)[0], '/'), $parts['port'], '/', '');
        }

        $base = rtrim($parts['path'], '/');

        if (str_starts_with($target, '/')) {
            return self::build($parts['scheme'], $parts['host'], $parts['port'], $target, '');
        }

        return self::build($parts['scheme'], $parts['host'], $parts['port'], $base.'/'.ltrim($target, '/'), '');
    }

    /**
     * Refuses an address before anything is asked of it, and returns the pin
     * the request must be sent to: the address that was just checked.
     *
     * @return list<string> CURLOPT_RESOLVE entries; empty when there is nothing to pin
     */
    public static function guard(string $url): array
    {
        $parts = self::parse($url);

        if (! in_array($parts['scheme'], ['http', 'https'], true)) {
            throw GrabFailed::unsafe('Only web links (http or https) can be grabbed.');
        }

        if (! in_array($parts['port'], self::ALLOWED_PORTS, true)) {
            throw GrabFailed::unsafe('That address asks for a port this service does not open.');
        }

        $host = $parts['host'];

        foreach (self::BLOCKED_SUFFIXES as $suffix) {
            if ($host === ltrim($suffix, '.') || str_ends_with($host, $suffix)) {
                throw GrabFailed::privateHost();
            }
        }

        $blocked = array_map(
            static fn ($entry): string => strtolower(trim((string) $entry)),
            array_filter((array) config('grabit.blocked_hosts', [])),
        );

        if (in_array($host, $blocked, true)) {
            throw GrabFailed::blocked('That host is not allowed on this platform.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (self::ipIsPrivate($host) && ! (bool) config('grabit.allow_private_hosts', false)) {
                throw GrabFailed::privateHost();
            }

            // A literal address is already the answer; there is no name to pin.
            return [];
        }

        $answers = self::resolve($host);

        if ($answers === []) {
            throw GrabFailed::unresolved($host);
        }

        $allowPrivate = (bool) config('grabit.allow_private_hosts', false);

        foreach ($answers as $ip) {
            if (self::ipIsPrivate($ip) && ! $allowPrivate) {
                throw GrabFailed::privateHost();
            }
        }

        if ($allowPrivate) {
            return [];
        }

        return [sprintf('%s:%d:%s', $host, $parts['port'], $answers[0])];
    }

    /**
     * @return list<string>
     */
    public static function resolve(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
        $answers = [];

        foreach ($records as $record) {
            foreach (['ip', 'ipv6'] as $key) {
                if (isset($record[$key]) && $record[$key] !== '') {
                    $answers[] = (string) $record[$key];
                }
            }
        }

        if ($answers === []) {
            $answers = array_map(strval(...), @gethostbynamel($host) ?: []);
        }

        return array_values(array_unique($answers));
    }

    public static function ipIsPrivate(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return true;
        }

        // A mapped IPv6 address still points into v4 space, and 6to4 and Teredo
        // both hide one inside, so the tail is checked through them.
        $embedded = self::embeddedV4($ip);

        return $embedded !== null && self::ipIsPrivate($embedded);
    }

    public static function embeddedV4(string $ip): ?string
    {
        if (! str_contains($ip, ':')) {
            return null;
        }

        $packed = @inet_pton($ip);

        if (! is_string($packed) || strlen($packed) !== 16) {
            return null;
        }

        $hex = bin2hex($packed);
        $mapped = str_starts_with($hex, '00000000000000000000ffff');
        $sixToFour = str_starts_with($hex, '2002');
        $teredo = str_starts_with($hex, '2001');

        if (! $mapped && ! $sixToFour && ! $teredo) {
            return null;
        }

        return long2ip((int) hexdec(substr($hex, -8)));
    }

    /**
     * A host, or any subdomain of it — `vm.tiktok.com` belongs to `tiktok.com`,
     * and the resolvers key off that.
     *
     * @param  list<string>  $domains
     */
    public static function hostIn(string $host, array $domains): bool
    {
        $host = strtolower(trim($host));

        foreach ($domains as $domain) {
            $domain = strtolower(trim((string) $domain));

            if ($domain !== '' && ($host === $domain || str_ends_with($host, '.'.$domain))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The name a member gets, from the address and what the host said.
     *
     * Mirrors the reference client's rule: the last path segment, separators
     * collapsed, control characters and shell-hostile punctuation replaced, a
     * trailing dot or space removed, and `.` / `..` refused — then a
     * content-type extension when the name does not carry one.
     */
    public static function nameFrom(string $url, ?string $contentType = null): string
    {
        $parts = self::parse($url);
        $segments = array_values(array_filter(explode('/', rawurldecode($parts['path'])), static fn ($s) => $s !== ''));
        $candidate = $segments === [] ? $parts['host'] : (string) end($segments);

        $name = self::safeName($candidate, 'download');

        if (self::extensionOf($name) === '' && is_string($contentType) && $contentType !== '') {
            $fromType = self::extensionForType($contentType);

            if ($fromType !== '') {
                $name .= '.'.$fromType;
            }
        }

        return $name;
    }

    public static function safeName(string $raw, string $fallback = 'download'): string
    {
        $name = str_replace(['/', '\\'], '_', $raw);
        $name = preg_replace('/[\x00-\x1f<>:"|?*]+/u', '_', $name) ?? $name;
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
        $name = rtrim($name, ". \t");

        if ($name === '' || $name === '.' || $name === '..') {
            $name = $fallback;
        }

        // Keep the stem readable and the extension whole: 140 characters of
        // name, because a filesystem that cuts a name in the middle of `.mp4`
        // hands the member a file nothing will open.
        if (mb_strlen($name) > 140) {
            $extension = self::extensionOf($name);
            $stem = mb_substr($name, 0, $extension === '' ? 140 : 140 - mb_strlen($extension) - 1);
            $name = rtrim($stem, '. ').($extension === '' ? '' : '.'.$extension);
        }

        return $name;
    }

    public static function extensionOf(string $name): string
    {
        $dot = strrpos($name, '.');

        if ($dot === false || $dot === 0) {
            return '';
        }

        $extension = strtolower(substr($name, $dot + 1));

        return preg_match('/^[a-z0-9]{1,8}$/', $extension) === 1 ? $extension : '';
    }

    /**
     * The extension a link is offering. Anything after the path is a query the
     * host invented, so `report.pdf?token=9` is a pdf and `/news.1` is not a file.
     */
    public static function extensionOfUrl(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);
        $path = is_string($path) ? rawurldecode($path) : '';

        return self::extensionOf($path === '' ? $url : $path);
    }

    public static function extensionForType(string $contentType): string
    {
        $type = strtolower(trim(explode(';', $contentType)[0]));

        return self::TYPE_EXTENSIONS[$type] ?? '';
    }

    /**
     * @return list<string>
     */
    public static function allowedExtensions(): array
    {
        return array_values(array_filter(array_map(
            static fn ($entry): string => strtolower(ltrim((string) $entry, '.')),
            (array) config('grabit.extensions.allowed', []),
        )));
    }

    /**
     * @return list<string>
     */
    public static function deniedExtensions(): array
    {
        return array_values(array_filter(array_map(
            static fn ($entry): string => strtolower(ltrim((string) $entry, '.')),
            (array) config('grabit.extensions.denied', []),
        )));
    }

    /**
     * The extension policy, asked before the body moves.
     */
    public static function assertExtensionAllowed(string $extension, string $contentType = ''): void
    {
        $extension = strtolower(ltrim($extension, '.'));

        if (in_array($extension, self::deniedExtensions(), true)) {
            throw GrabFailed::fileType(sprintf(
                'Files that end in .%s are not grabbed on this platform.',
                $extension,
            ));
        }

        $allowed = self::allowedExtensions();

        if ($extension !== '' && in_array($extension, $allowed, true)) {
            return;
        }

        $fromType = self::extensionForType($contentType);

        if ($fromType !== '' && in_array($fromType, $allowed, true)) {
            return;
        }

        throw GrabFailed::fileType($extension === ''
            ? 'That link does not name a file this platform can hold.'
            : sprintf('A .%s file is not on the list of types this platform grabs.', $extension));
    }

    public static function randomToken(): string
    {
        return bin2hex(random_bytes(16));
    }
}
