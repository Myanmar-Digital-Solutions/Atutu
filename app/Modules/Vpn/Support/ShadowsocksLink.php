<?php

declare(strict_types=1);

namespace App\Modules\Vpn\Support;

use InvalidArgumentException;

/**
 * One Shadowsocks server, as published in a `ss://` link.
 *
 * This is the server-side twin of `parseShadowsocks()` in
 * `Mobile/lib/features/vpn/data/vpn_engine.dart`, and the two must keep refusing the same
 * things: a member who imports a link on the web and connects with it on the phone should
 * not meet two different rules about what a usable server is. Both families the upstream
 * project publishes are accepted — SIP002 (`ss://base64(method:password)@host:port#label`)
 * and the legacy form that base64-encodes the whole endpoint.
 *
 * The original string is kept verbatim in `link`, because re-rendering it would drop the
 * query parameters that decide how the hop is carried (`type=ws`, `host=`, `path=`,
 * `security=`, `sni=`). Only the parsed half is duplicated into plain columns.
 */
final class ShadowsocksLink
{
    /**
     * AEAD ciphers — what a modern server exports and what the bundled core is built for.
     *
     * @var list<string>
     */
    public const AEAD = [
        'aes-128-gcm',
        'aes-256-gcm',
        'chacha20-ietf-poly1305',
        'chacha20-poly1305',
        'xchacha20-ietf-poly1305',
        '2022-blake3-aes-128-gcm',
        '2022-blake3-aes-256-gcm',
        '2022-blake3-chacha20-poly1305',
    ];

    /**
     * Stream ciphers from the pre-SIP003 era, which an upstream server may still offer.
     *
     * @var list<string>
     */
    public const LEGACY = [
        'rc4', 'rc4-md5', 'table', 'salsa20', 'aes-128-cfb', 'aes-192-cfb', 'aes-256-cfb',
        'aes-128-ctr', 'aes-192-ctr', 'aes-256-ctr', 'aes-128-ofb', 'aes-192-ofb', 'aes-256-ofb',
        'camellia-128-cfb', 'camellia-192-cfb', 'camellia-256-cfb', 'bf-cfb', 'seed-cfb',
        'idea-cfb', 'des-cfb', 'rc2-cfb',
    ];

    private function __construct(
        public readonly string $link,
        public readonly string $host,
        public readonly int $port,
        public readonly string $cipher,
        public readonly string $remark,
        public readonly ?string $transport,
        public readonly bool $isIpv6,
        public readonly int $passwordLength,
    ) {}

    /**
     * @throws InvalidArgumentException with a message written for the member who pasted it
     */
    public static function parse(string $link): self
    {
        $trimmed = trim($link);

        if (! str_starts_with($trimmed, 'ss://')) {
            throw new InvalidArgumentException('Only ss:// (Shadowsocks) links are supported here.');
        }

        $body = substr($trimmed, strlen('ss://'));
        $remark = '';

        if (($fragment = strpos($body, '#')) !== false) {
            $remark = rawurldecode(str_replace('+', '%20', substr($body, $fragment + 1)));
            $body = substr($body, 0, $fragment);
        }

        $transport = null;

        if (($query = strpos($body, '?')) !== false) {
            $tail = substr($body, $query + 1);
            $body = substr($body, 0, $query);

            if (str_contains($tail, 'plugin=')) {
                // Named after what the member pasted, because the failure they would
                // otherwise reach is a silent timeout: the bundled core never starts a
                // SIP003 plugin, so the hop it builds is not the one the server listens for.
                throw new InvalidArgumentException(
                    'This server uses a SIP003 plugin (obfs / v2ray-plugin), which this build does not run. '
                    .'Re-export it with a ws or grpc transport instead.',
                );
            }

            $kind = self::queryValue($tail, 'type');
            $transport = $kind === null ? null : strtolower($kind);
        }

        // Base64 has no '@', so an authority without one is the legacy whole-link form.
        $endpoint = $body;

        if (! str_contains($body, '@')) {
            $decoded = self::decode($body);

            if ($decoded === null || ! str_contains($decoded, '@')) {
                throw new InvalidArgumentException('That is not a readable ss:// link.');
            }

            $endpoint = $decoded;
        }

        // A password may legally contain '@', so the separator is the last one.
        $at = strrpos($endpoint, '@');

        if ($at === false || $at === 0) {
            throw new InvalidArgumentException('That is not a readable ss:// link.');
        }

        $hostPort = substr($endpoint, $at + 1);
        $separator = strrpos($hostPort, ':');
        $host = $separator === false
            ? $hostPort
            : substr($hostPort, 0, $separator);
        $host = trim($host, '[]');
        $port = $separator === false ? -1 : (int) substr($hostPort, $separator + 1);

        if ($host === '') {
            throw new InvalidArgumentException('The link has no server address.');
        }

        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('The link has no usable server port.');
        }

        $pair = self::decode(substr($endpoint, 0, $at));
        $colon = $pair === null ? false : strpos($pair, ':');

        if ($colon === false || $colon === 0) {
            throw new InvalidArgumentException('The link has no cipher (method). Re-export it from the server.');
        }

        $cipher = strtolower(trim(substr((string) $pair, 0, $colon)));
        $password = substr((string) $pair, $colon + 1);

        if ($cipher === '') {
            throw new InvalidArgumentException('The link has no cipher (method). Re-export it from the server.');
        }

        if ($cipher === 'none' || trim($password) === '') {
            throw new InvalidArgumentException('This link is an unencrypted (method=none) hop. Not allowed.');
        }

        return new self(
            link: $trimmed,
            host: $host,
            port: $port,
            cipher: $cipher,
            remark: $remark === '' ? $host.':'.$port : $remark,
            transport: $transport,
            isIpv6: str_contains($host, ':'),
            passwordLength: strlen($password),
        );
    }

    /**
     * What a member should know about a server before they trust a tunnel to it.
     *
     * Nothing here opens a socket: the platform is not an exit node and does not probe
     * servers members bring. These are facts already present in the link, which is why the
     * web console can answer them at all — and why a stored row can be assessed from its
     * parsed columns without ever decrypting the password it carries.
     *
     * The levels are the ones `MailDiagnostics` already uses for the same kind of list:
     * `error` stops a tunnel being trusted, `warn` says it may not work, `info` is context,
     * `ok` is a thing that was done right.
     *
     * @return list<array{level: string, message: string}>
     */
    public static function notesFor(
        string $cipher,
        ?string $transport,
        int $passwordLength,
        bool $isIpv6,
    ): array {
        $notes = [];

        if (in_array($cipher, self::LEGACY, true)) {
            $notes[] = [
                'level' => 'error',
                'message' => $cipher.' is a pre-AEAD stream cipher. It has known forgeries, and '
                    .'the Xray core this app bundles may refuse it outright.',
            ];
        } elseif (! in_array($cipher, self::AEAD, true)) {
            $notes[] = [
                'level' => 'warn',
                'message' => $cipher.' is not a cipher this app recognises. If the connection '
                    .'never reaches CONNECTED, check the server exports one of aes-256-gcm, aes-128-gcm '
                    .'or chacha20-ietf-poly1305.',
            ];
        }

        if ($transport === null) {
            $notes[] = [
                'level' => 'info',
                'message' => 'Plain TCP, no transport wrapper. That is the usual Shadowsocks setup; '
                    .'a ws or grpc transport with TLS is harder for a network to single out.',
            ];
        } else {
            $notes[] = ['level' => 'ok', 'message' => 'Carried over '.$transport.'.'];
        }

        if ($passwordLength > 0 && $passwordLength < 8) {
            $notes[] = [
                'level' => 'warn',
                'message' => 'The password is '.$passwordLength.' characters. '
                    .'Short passwords undo the cipher no matter which one the link names.',
            ];
        }

        if ($isIpv6) {
            $notes[] = [
                'level' => 'info',
                'message' => 'This server is reached over IPv6. It stays unreachable on a network without it.',
            ];
        }

        return $notes;
    }

    /**
     * @return list<array{level: string, message: string}>
     */
    public function diagnostics(): array
    {
        return self::notesFor($this->cipher, $this->transport, $this->passwordLength, $this->isIpv6);
    }

    /**
     * A link that identifies the server without handing out its password.
     *
     * This is what every list response carries; the plaintext travels only through the
     * one endpoint whose purpose is to be handed to a tunnel.
     */
    public function masked(): string
    {
        $host = $this->isIpv6 ? '['.$this->host.']' : $this->host;

        return 'ss://'.urlencode($this->cipher).':••••@'.$host.':'.$this->port
            .($this->transport === null ? '' : '?type='.$this->transport)
            .'#'.rawurlencode($this->remark);
    }

    /**
     * One parameter out of a link's query string, percent-decoded. Written by hand because
     * `parse_str()` rewrites dotted and bracketed keys, and server operators do put odd
     * names in these links.
     */
    private static function queryValue(string $query, string $wanted): ?string
    {
        foreach (explode('&', $query) as $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');

            if (strcasecmp(rawurldecode($name), $wanted) === 0) {
                $decoded = rawurldecode($value);

                return $decoded === '' ? null : $decoded;
            }
        }

        return null;
    }

    /**
     * Base64url, unpadded or not. A value that already looks like `method:password` is
     * returned untouched, and anything undecodable comes back as null rather than a guess.
     */
    private static function decode(string $value): ?string
    {
        if (str_contains($value, ':')) {
            return $value;
        }

        $candidate = strtr($value, '-_', '+/');
        $remainder = strlen($candidate) % 4;

        if ($remainder > 0) {
            $candidate .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode($candidate, true);

        if ($decoded === false || ! self::isUtf8($decoded)) {
            return null;
        }

        return $decoded;
    }

    private static function isUtf8(string $value): bool
    {
        return preg_match('//u', $value) === 1;
    }
}
