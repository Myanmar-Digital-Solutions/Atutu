<?php

namespace App\Modules\EBooks\Support;

/**
 * Ordering and grouping Myanmar author names the way a Myanmar reader expects them.
 *
 * Two things make this more than a string comparison:
 *
 * 1. The database's usual collation sorts by codepoint, which puts the Myanmar block in
 *    alphabetical order by accident of history (က is U+1000 through အ is U+101D) but places
 *    it *after* Latin, and mixes digits and punctuation in. A shelf that opens with "Aung
 *    Win" and puts "ဦးပုည" under a heading of "#" is alphabetically correct and useless.
 * 2. A name is filed by its first pronounced consonant, so the grouping letter is the first
 *    real letter of the word with anything the reader does not pronounce stripped away.
 *
 * Latin names are kept, in their own order, after the native letters — plenty of Myanmar
 * authors publish under an English byline.
 */
class MyanmarAlphabet
{
    /**
     * The native consonant letters in traditional recitation order. Their codepoints happen
     * to already be in this order, which is why grouping is a lookup rather than a table.
     */
    public const LETTERS = [
        'က', 'ခ', 'ဂ', 'ဃ', 'င',
        'စ', 'ဈ', 'ဉ', 'ဋ', 'ဌ', 'ဍ', 'ဎ', 'ဏ',
        'တ', 'ဓ', 'ဒ', 'န',
        'ပ', 'ဖ', 'ဗ', 'ဘ', 'မ',
        'ယ', 'ရ', 'လ', 'ဝ',
        'သ', 'ဟ', 'ဠ', 'အ',
        'ဢ', 'ဣ', 'ဤ', 'ဥ', 'ဦ', 'ဧ', 'ဨ', 'ဩ', 'ဪ',
    ];

    /**
     * The letter part of the Myanmar block: the consonants, the Mon `အ`, and the independent
     * vowels a name can open with — ဦးပုည, ဧ, ဩ — which is exactly the group an author index
     * must not drop into "#". Marks and digits from U+102B up can never be a filing letter.
     */
    private const LETTER_FIRST = 0x1000;

    private const LETTER_LAST = 0x102A;

    /**
     * @var list<string>
     */
    public const LATIN = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L', 'M', 'N', 'O', 'P', 'Q', 'R', 'S', 'T', 'U', 'V', 'W', 'X', 'Y', 'Z'];

    public const OTHER = '#';

    /**
     * Marks a reader never sees but which break first-letter detection when they survive a
     * copy-paste from a PDF or a web page.
     */
    private const INVISIBLE = ["\u{200B}", "\u{200C}", "\u{200D}", "\u{2060}", "\u{FEFF}"];

    /**
     * Combining marks: the vowels and tones that sit around a consonant. A name filed under
     * its consonant starts with the consonant, so these are skipped when finding the letter
     * and folded away when two spellings should sort together.
     */
    private const COMBINING = [
        "\u{102B}", "\u{102C}", "\u{102D}", "\u{102E}", "\u{102F}", "\u{1030}",
        "\u{1032}", "\u{1036}", "\u{1037}", "\u{1038}", "\u{103A}", "\u{1071}",
        "\u{1072}", "\u{1073}", "\u{1074}", "\u{1075}", "\u{1076}", "\u{1077}",
        "\u{1078}", "\u{1079}", "\u{107A}",
    ];

    /**
     * The heading a name belongs under: a native letter, a Latin capital, or "#".
     */
    public static function initial(?string $name): string
    {
        $letter = mb_substr(static::lead($name), 0, 1);

        if ($letter === '') {
            return self::OTHER;
        }

        $ordinal = mb_ord($letter);

        if ($ordinal !== false && $ordinal >= self::LETTER_FIRST && $ordinal <= self::LETTER_LAST) {
            return $letter;
        }

        $upper = mb_strtoupper($letter);

        return in_array($upper, self::LATIN, true) ? $upper : self::OTHER;
    }

    /**
     * A key that sorts the way this class reads the alphabet: native letters first in
     * recitation order, then Latin, then everything else, each group compared internally by
     * codepoint. Compare two of these with `<=>` or use one as an array key.
     */
    public static function sortKey(?string $name): string
    {
        $initial = static::initial($name);
        return sprintf('%d-%s-%s', static::band($initial), $initial, static::fold($name));
    }

    /**
     * Every group heading in the order a reader expects them, trimmed to the groups that
     * actually have names in them. Input is a list of names; output is `[heading => names]`.
     *
     * @param  list<string>  $names
     * @return array<string, list<string>>
     */
    public static function group(array $names): array
    {
        $groups = [];

        foreach ($names as $name) {
            $groups[static::initial($name)][] = $name;
        }

        return static::sortedGroups($groups);
    }

    /**
     * @param  array<string, list<string>>  $groups
     * @return array<string, list<string>>
     */
    public static function sortedGroups(array $groups): array
    {
        $order = array_flip([...self::LETTERS, ...self::LATIN, self::OTHER]);
        $keys = array_keys($groups);
        usort($keys, fn (string $a, string $b): int => ($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX));

        $out = [];

        foreach ($keys as $key) {
            $names = $groups[$key];
            usort($names, fn (string $a, string $b): int => static::compare($a, $b));
            $out[$key] = $names;
        }

        return $out;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  callable(array<string, mixed>): ?string  $nameOf
     * @return array<int, array<string, mixed>>
     */
    public static function sortRows(array $rows, callable $nameOf): array
    {
        $decorated = [];

        foreach ($rows as $index => $row) {
            $decorated[] = [static::sortKey($nameOf($row)), (string) $index, $row];
        }

        usort($decorated, fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return array_map(fn (array $entry): array => $entry[2], $decorated);
    }

    public static function compare(?string $a, ?string $b): int
    {
        return static::sortKey($a) <=> static::sortKey($b);
    }

    /**
     * Search-folded text: invisible joiners gone, spacing and stacking vowel marks removed,
     * digits unified, case folded. Two spellings that a reader considers the same word come
     * out equal, which is what makes a Myanmar query match a Myanmar title.
     */
    public static function normalize(?string $text): string
    {
        $text = str_replace(self::INVISIBLE, '', (string) $text);
        $text = str_replace(self::COMBINING, '', $text);
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return mb_strtolower(trim($text));
    }

    /**
     * The first character a reader actually pronounces, with quotes, brackets and honorific
     * punctuation cleared away.
     */
    private static function lead(?string $name): string
    {
        $text = str_replace(self::INVISIBLE, '', (string) $name);

        // Skip anything that is neither a letter nor a digit: quotes, brackets, leading
        // spaces, and the marks a copied title carries in front of the real first letter.
        $length = mb_strlen($text);

        for ($i = 0; $i < $length; $i++) {
            $char = mb_substr($text, $i, 1);

            if (preg_match('/[\p{L}\p{N}]/u', $char) === 1) {
                return mb_substr($text, $i);
            }
        }

        return '';
    }

    /**
     * Text with combining marks removed, used as the tie-breaker inside a group so "က" and
     * "ကာ" sit next to each other rather than at opposite ends of the section.
     */
    private static function fold(?string $name): string
    {
        $text = str_replace(self::INVISIBLE, '', (string) $name);
        $text = str_replace(self::COMBINING, '', $text);

        return mb_convert_case($text, MB_CASE_LOWER);
    }

    /**
     * @return int 0 for native letters, 1 for Latin, 2 for everything else
     */
    private static function band(string $initial): int
    {
        if (in_array($initial, self::LETTERS, true)) {
            return 0;
        }

        return in_array($initial, self::LATIN, true) ? 1 : 2;
    }
}
