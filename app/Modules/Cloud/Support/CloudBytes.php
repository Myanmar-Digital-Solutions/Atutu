<?php

namespace App\Modules\Cloud\Support;

/**
 * Byte counts as a person reads them.
 *
 * The API always sends integers because a client needs the exact figure to draw a ring;
 * every place a number is shown to a human needs it rounded to the unit that makes the
 * size obvious, and the console has enough of those to be worth one rule instead of four.
 */
final class CloudBytes
{
    public const KB = 1024;

    public const MB = 1048576;

    public const GB = 1073741824;

    public static function format(?int $bytes): string
    {
        $bytes = max(0, (int) $bytes);

        return match (true) {
            $bytes >= self::GB => number_format($bytes / self::GB, 2).' GB',
            $bytes >= self::MB => number_format($bytes / self::MB, 1).' MB',
            $bytes >= self::KB => number_format($bytes / self::KB, 1).' KB',
            default => $bytes.' B',
        };
    }
}
