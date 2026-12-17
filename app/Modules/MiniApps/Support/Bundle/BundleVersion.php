<?php

namespace App\Modules\MiniApps\Support\Bundle;

/**
 * Comparison for the dotted versions this platform uses (`1.2`, `1.2.0`, `1.2.0-rc1`).
 *
 * `version_compare()` alone will not decide a rollout: a host build of `1.10.0` is
 * newer than `1.9.0`, and a release whose floor the phone has not reached must be held
 * back rather than installed and found broken.
 */
final class BundleVersion
{
    public const MIN = '0.0.0';

    /**
     * True when `$version` is at least `$floor`. A missing floor asks nothing.
     */
    public static function atLeast(?string $version, ?string $floor): bool
    {
        if ($floor === null || trim($floor) === '') {
            return true;
        }

        if ($version === null || trim($version) === '') {
            return false;
        }

        return version_compare(self::normalize($version), self::normalize($floor), '>=');
    }

    /**
     * True when the two differ, ignoring a trailing `.0` nobody typed.
     */
    public static function differs(?string $installed, ?string $wanted): bool
    {
        return self::normalize($installed) !== self::normalize($wanted);
    }

    public static function isValid(?string $version): bool
    {
        return (bool) preg_match('/^\d+(\.\d+){0,3}(-(?:[1-9A-Za-z.-]+))?$/', trim((string) $version));
    }

    /**
     * @return string one of the four parts `version_compare()` expects
     */
    public static function normalize(?string $version): string
    {
        $value = trim((string) $version);

        if ($value === '') {
            return self::MIN;
        }

        [$core] = explode('-', $value, 2);
        $parts = array_slice(explode('.', $core) + ['', '', '', ''], 0, 4);

        return implode('.', array_map(static fn ($part): string => $part === '' ? '0' : $part, $parts));
    }
}
