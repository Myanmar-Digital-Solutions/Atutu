<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Exceptions;

use RuntimeException;

/*
 * One exception, one reason.
 *
 * The reason is what the client paints: a queue row shows `error_code` next to a
 * sentence, and the same sentence has to mean the same thing in English and
 * Burmese without the server holding both. `retryable` is the other half of the
 * contract — a rate limit is worth another attempt, a private post is not, and
 * the engine decides whether to re-queue from that flag rather than from a
 * status code it cannot see into.
 *
 * `\Exception` already owns a `$code`, and it is an int, so the machine token
 * lives under its own name rather than in the one the base class reserved.
 */
class GrabFailed extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        string $message,
        public readonly string $reason = 'failed',
        public readonly string $hint = '',
        public readonly bool $retryable = false,
        public readonly int $status = 422,
        public readonly array $context = [],
    ) {
        parent::__construct($message);
    }

    public static function emptyLink(): self
    {
        return new self('Please paste a link.', 'empty_link', 'Copy the address from the app or page you were watching.');
    }

    public static function unsafe(string $message): self
    {
        return new self($message, 'bad_url');
    }

    public static function privateHost(): self
    {
        return new self(
            'That address is inside a private network, so Atutu will not open it.',
            'private_host',
            'Links to a router, a local server or a cloud metadata address cannot be grabbed.',
        );
    }

    public static function blocked(string $message): self
    {
        return new self($message, 'blocked_host');
    }

    public static function unresolved(string $host): self
    {
        return new self(
            "No address was found for [{$host}].",
            'unresolved_host',
            'Check the spelling of the link, or open it in a browser first.',
            retryable: true,
        );
    }

    public static function fileType(string $message): self
    {
        return new self($message, 'file_type');
    }

    public static function unsupported(string $message, string $hint = ''): self
    {
        return new self($message, 'unsupported_site', $hint);
    }

    public static function turnedOff(string $site): self
    {
        return new self(
            "{$site} links are turned off on this platform.",
            'source_disabled',
            'An operator can switch the source back on in GrabIT settings.',
        );
    }

    public static function unavailable(string $message = 'That video is not available.', string $hint = 'It may be private, region-locked or removed.'): self
    {
        return new self($message, 'unavailable', $hint);
    }

    public static function privatePost(): self
    {
        return new self(
            'That post needs a login, and Atutu holds no account on any site.',
            'private_post',
            'Ask the owner to make it public, or save the file from your own session.',
        );
    }

    public static function removed(): self
    {
        return new self('That post is no longer there.', 'removed', 'The link may have been deleted or the account closed.');
    }

    public static function rateLimited(string $hint = ''): self
    {
        return new self(
            'The site is answering too slowly to be asked again right now.',
            'rate_limited',
            $hint,
            retryable: true,
            status: 429,
        );
    }

    public static function timeout(): self
    {
        return new self('The site took too long to answer.', 'timeout', retryable: true, status: 504);
    }

    public static function network(string $hint = ''): self
    {
        return new self('The site could not be reached.', 'network', $hint, retryable: true, status: 502);
    }

    public static function siteChanged(string $message, string $hint = ''): self
    {
        return new self($message, 'site_changed', $hint);
    }

    public static function noStreams(string $message = 'Nothing playable was found at that link.', string $hint = ''): self
    {
        return new self($message, 'no_streams', $hint);
    }

    /**
     * The page opened fine and there was no post inside it — a profile, a
     * sound, an effect page, or a share link that lost its id on the way.
     */
    public static function noVideo(string $message, string $hint = ''): self
    {
        return new self($message, 'no_video', $hint);
    }

    public static function liveUnsupported(): self
    {
        return new self(
            'A live broadcast is not a file, so it cannot be grabbed here.',
            'live_unsupported',
            'Wait until it is published as a recording, then grab that link.',
        );
    }

    /**
     * The honest answer for a site that publishes one muxed file: cutting the
     * sound out of it is a transcode, and this platform runs no converter.
     */
    public static function audioUnsupported(): self
    {
        return new self(
            'This site hands out one file with the sound already inside it.',
            'audio_unsupported',
            'Grab the video instead, or save the sound from your own music app.',
        );
    }

    /**
     * A link that starts at https and lands on plain http somewhere along the
     * way: the hop is where the bytes can be swapped while the card still says
     * the address was secure.
     */
    public static function downgrade(): self
    {
        return new self(
            'That link dropped to an unsecured address.',
            'insecure_redirect',
            'A secure link that hands off to an insecure one is not grabbed here.',
        );
    }

    public static function tooLarge(string $message, string $hint = ''): self
    {
        return new self($message, 'too_large', $hint);
    }

    public static function quota(string $message, string $hint = ''): self
    {
        return new self($message, 'quota', $hint, retryable: true, status: 429);
    }

    public static function expired(): self
    {
        return new self(
            'Atutu no longer holds this file.',
            'expired',
            'Grab it again — a copy is kept for a limited time.',
        );
    }

    public static function http(int $status, string $host = ''): self
    {
        $suffix = $host === '' ? '' : " ({$host})";

        if ($status === 401 || $status === 403) {
            return self::privatePost();
        }

        if ($status === 404 || $status === 410) {
            return self::removed();
        }

        if ($status === 429) {
            return self::rateLimited("HTTP {$status}{$suffix}");
        }

        return new self(
            'The site answered with an error.'.($status >= 500 ? ' It is usually worth trying again.' : ''),
            'http_error',
            "HTTP {$status}{$suffix}",
            retryable: $status >= 500,
            status: $status >= 500 ? 502 : 422,
        );
    }
}
