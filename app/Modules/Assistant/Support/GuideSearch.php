<?php

namespace App\Modules\Assistant\Support;

use App\Modules\Shared\Support\SearchText;

/**
 * Word-overlap ranking for the built-in guide.
 *
 * Deliberately arithmetic rather than a model: the question is folded into words
 * (`SearchText` turns Zawgyi into the same tokens as Unicode, so a member may
 * type either) and each catalogue entry is scored for the words it owns. A
 * whole-alias match is worth far more than a shared word, so "approve leave"
 * beats a page that merely mentions leave; two entries level, the one the asker
 * is standing in front of wins, and the one their seat can actually open wins
 * next. That is the entire intelligence of the bot, which means an answer can be
 * re-derived by reading these nine lines rather than by asking a service.
 */
class GuideSearch
{
    /**
     * Below this, the catalogue has not really matched and the bot should say so.
     *
     * One shared word ("change", "invoice") makes a topic, not a question, so a
     * lone title word is deliberately short of the bar: a match has to be backed
     * by a second signal — another word, or a phrase that actually overlaps.
     */
    public const MIN_SCORE = 6;

    private const STOPWORDS = [
        'a', 'an', 'am', 'and', 'any', 'are', 'at', 'be', 'but', 'by', 'can', 'cant', 'cannot', 'did', 'do',
        'does', 'for', 'from', 'get', 'got', 'have', 'how', 'i', 'if', 'in', 'is', 'it', 'its', 'just', 'let',
        'me', 'my', 'need', 'of', 'on', 'or', 'our', 'out', 'please', 'show', 'so', 'tell', 'than', 'that',
        'the', 'their', 'them', 'there', 'these', 'this', 'to', 'up', 'us', 'want', 'we', 'were', 'what',
        'when', 'where', 'which', 'who', 'why', 'will', 'with', 'would', 'you', 'your',
    ];

    /**
     * @param  array<string, array<string, mixed>>  $entries
     * @param  (callable(string): int)|null  $bonus  an extra nudge per entry key, e.g. what the seat can open
     * @return list<array{key: string, score: int}>
     */
    public static function rank(string $question, array $entries, ?string $currentApp = null, ?callable $bonus = null): array
    {
        $needle = self::phrase($question);
        $words = self::words($question);

        if ($needle === '' || $words === []) {
            return [];
        }

        $scored = [];

        foreach ($entries as $key => $entry) {
            $score = self::score($needle, $words, (array) $entry, $currentApp);

            if ($bonus !== null) {
                $score += $bonus((string) $key);
            }

            if ($score >= self::MIN_SCORE) {
                $scored[] = ['key' => (string) $key, 'score' => $score];
            }
        }

        usort($scored, static fn (array $a, array $b): int => $b['score'] <=> $a['score'] ?: strcmp($a['key'], $b['key']));

        return $scored;
    }

    /**
     * @param  list<string>  $words
     * @param  array<string, mixed>  $entry
     */
    private static function score(string $needle, array $words, array $entry, ?string $currentApp): int
    {
        $aliases = array_map(static fn ($alias): string => self::phrase((string) $alias), (array) ($entry['aliases'] ?? []));
        $score = 0;

        foreach ($aliases as $alias) {
            if ($alias === '') {
                continue;
            }
            if ($alias === $needle) {
                $score += 40;
            } elseif (count(explode(' ', $alias)) > 1 && str_contains($needle, $alias)) {
                $score += 14;
            } elseif (mb_strlen($needle) >= 8 && str_contains($alias, $needle)) {
                $score += 8;
            }
        }

        $title = self::words((string) ($entry['title'] ?? ''));
        $aliasWords = [];

        foreach ($aliases as $alias) {
            foreach (self::words($alias) as $word) {
                $aliasWords[$word] = true;
            }
        }

        foreach ((array) ($entry['group'] ?? []) as $group) {
            foreach (self::words((string) $group) as $word) {
                $aliasWords[$word] = true;
            }
        }

        foreach ($words as $word) {
            if (in_array($word, $title, true)) {
                $score += 5;
            } elseif (isset($aliasWords[$word])) {
                $score += 2;
            }
        }

        if ($currentApp !== null) {
            foreach ((array) ($entry['destinations'] ?? []) as $destination) {
                if (is_array($destination) && ($destination['app'] ?? null) === $currentApp) {
                    $score += 3;

                    break;
                }
            }
        }

        return $score;
    }

    /**
     * The question as one lowercase line, punctuation gone, so an alias written
     * without the asker's question mark still sits inside it.
     */
    public static function phrase(string $text): string
    {
        $text = mb_strtolower(SearchText::normalize(trim($text)), 'UTF-8');
        $text = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text) ?? '';
        $text = preg_replace('/\s+/u', ' ', $text) ?? '';
        $text = trim($text);

        // A Zawgyi question has to be compared against Unicode aliases.
        foreach (SearchText::variants($text) as $variant) {
            if ($variant !== $text && trim((string) $variant) !== '') {
                return self::phrase((string) $variant);
            }
        }

        return $text;
    }

    /**
     * @return list<string>
     */
    public static function words(string $text): array
    {
        $phrase = self::phrase($text);

        if ($phrase === '') {
            return [];
        }

        $words = [];

        foreach (explode(' ', $phrase) as $word) {
            foreach (SearchText::variants($word) as $variant) {
                $variant = self::stem((string) $variant);

                if ($variant !== '' && ! in_array($variant, self::STOPWORDS, true)) {
                    $words[$variant] = true;
                }
            }
        }

        return array_keys($words);
    }

    /**
     * Enough morphology to let "invoices" find "invoice" without a stemmer.
     */
    private static function stem(string $word): string
    {
        if (mb_strlen($word) > 4 && str_ends_with($word, 's') && ! str_ends_with($word, 'ss')) {
            return substr($word, 0, -1);
        }

        return $word;
    }
}
