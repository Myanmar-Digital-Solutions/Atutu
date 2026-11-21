<?php

namespace App\Modules\Shared\Support;

use App\Modules\Dictionary\Support\ZawgyiConverter;
use Throwable;

/**
 * Turns what a member typed into something a catalogue column can be matched on.
 *
 * Myanmar text reaches Atutu in two incompatible encodings — Unicode and Zawgyi —
 * and a raw LIKE comparing one against the other returns nothing while looking
 * exactly like a database with no such row in it. The web client already folds
 * zero-width joiners and Myanmar spacing marks before comparing service names;
 * this is the same rule on the server, so a term means the same thing in both
 * places instead of being normalised twice in two different ways.
 *
 * Folding is one-directional: a Zawgyi term also matches the Unicode table, but a
 * Unicode term does not find a Zawgyi row, because the repository has no
 * Unicode-to-Zawgyi converter.
 */
final class SearchText
{
    /**
     * The Myanmar block, covering letters, medial signs, digits and punctuation.
     */
    private const MYANMAR = '/[\x{1000}-\x{109F}]/u';

    /**
     * @var list<string>
     */
    private const INVISIBLE = ["\u{200B}", "\u{200C}", "\u{200D}"];

    /**
     * Collapse the spacing a member cannot see but a LIKE comparison can trip on.
     */
    public static function normalize(string $value): string
    {
        $value = str_replace(self::INVISIBLE, '', $value);
        $value = str_replace(["\u{104A}", "\u{104B}"], ' ', $value);
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return trim($value);
    }

    /**
     * Every spelling of the term worth querying, most literal first.
     *
     * @return list<string>
     */
    public static function variants(string $term): array
    {
        $term = self::normalize($term);

        if ($term === '') {
            return [];
        }

        $variants = [$term];

        if (preg_match(self::MYANMAR, $term) === 1) {
            $unicode = self::toUnicode($term);

            if ($unicode !== '' && ! in_array($unicode, $variants, true)) {
                $variants[] = $unicode;
            }
        }

        return $variants;
    }

    /**
     * LIKE patterns for every variant, with the user's own wildcards disarmed.
     *
     * @return list<string>
     */
    public static function likes(string $term): array
    {
        return array_map(
            static fn (string $variant): string => '%'.addcslashes($variant, '%_\\').'%',
            self::variants($term),
        );
    }

    /**
     * The single pattern for a caller that compares one term against one column.
     */
    public static function like(string $term): string
    {
        return self::likes($term)[0] ?? '%%';
    }

    public static function isMyanmar(string $term): bool
    {
        return preg_match(self::MYANMAR, $term) === 1;
    }

    private static function toUnicode(string $term): string
    {
        try {
            return self::normalize(ZawgyiConverter::toUnicode($term));
        } catch (Throwable) {
            // A term the ported converter cannot chew on is still worth searching
            // in the encoding it arrived in.
            return '';
        }
    }
}
