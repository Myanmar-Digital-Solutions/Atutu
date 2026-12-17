<?php

namespace App\Modules\MiniApps\Support\Bundle;

/**
 * How a mini app reaches the phone.
 *
 * The three tiers are the only ways a Flutter release build can gain a screen after
 * it ships: Dart is compiled ahead-of-time, so a downloaded module is either drawn by
 * a renderer that already exists (sdui) or run inside a web container (web). Anything
 * that needs platform code stays compiled in and is reported as `native`.
 */
final class BundleTier
{
    /** Compiled into the app binary; nothing to download. */
    public const NATIVE = 'native';

    /** A JSON page spec the kernel's renderer draws with native widgets. */
    public const SDUI = 'sdui';

    /** An HTML/JS bundle the kernel runs in a sandboxed WebView. */
    public const WEB = 'web';

    /**
     * @var list<string>
     */
    public const ALL = [self::NATIVE, self::SDUI, self::WEB];

    /**
     * Downloadable tiers, which are the ones that carry an artifact.
     *
     * @var list<string>
     */
    public const REMOTE = [self::SDUI, self::WEB];

    public static function isKnown(?string $tier): bool
    {
        return in_array($tier, self::ALL, true);
    }

    public static function isRemote(?string $tier): bool
    {
        return in_array($tier, self::REMOTE, true);
    }

    /**
     * Coerce a manifest or bundle value, falling back to the compiled tier so a typo
     * cannot silently turn a native app into a downloadable one.
     */
    public static function normalize(?string $tier): string
    {
        $value = strtolower(trim((string) $tier));

        return self::isKnown($value) ? $value : self::NATIVE;
    }
}
