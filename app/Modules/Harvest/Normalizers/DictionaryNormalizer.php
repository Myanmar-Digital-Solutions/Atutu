<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Normalizers;

use App\Modules\Harvest\Contracts\ContentNormalizer;
use App\Modules\Harvest\Models\HarvestSource;
use App\Modules\Harvest\Services\HarvestAi;
use App\Modules\Harvest\Support\HarvestCategories;
use App\Modules\Harvest\Support\HarvestDraft;
use App\Modules\Harvest\Support\HarvestReader;
use Illuminate\Support\Str;

/*
 * A word page into a dictionary entry.
 *
 * `dictionary_entries` is a Myanmar-English table: `myanmar` is not nullable, and
 * an English Wiktionary page will not fill it. So the assistant is asked for the
 * gloss — from the page text it is shown, which is what makes the queue reviewable
 * — and a row it cannot translate is dropped rather than published with the
 * English word pasted into the Burmese column. That would be a wrong answer in
 * the one place members look when they want the right one.
 *
 * A Wiktionary extract is the whole article: section headers, pronunciation,
 * quotes. The first `#` line is the first definition, and an admin can read the
 * rest against the page it came from.
 */
final class DictionaryNormalizer implements ContentNormalizer
{
    public function __construct(private readonly HarvestAi $ai) {}

    public function target(): string
    {
        return 'dictionary';
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public function normalize(array $row, HarvestSource $source): ?HarvestDraft
    {
        $word = HarvestReader::text($row, ['word', 'term', 'headword', 'title', 'name'], 120);

        if ($word === null) {
            return null;
        }

        $extract = HarvestReader::text($row, ['extract', 'text', 'content', 'article'], 6000);
        $gloss = $this->firstGloss($row, $extract);
        $shaped = $this->shape($word, (string) ($extract ?? $gloss ?? ''));

        $myanmar = $shaped['myanmar']
            ?? HarvestReader::text($row, ['myanmar', 'burmese', 'mm', 'translation', 'myanmar_word'], 255);
        $definition = $shaped['definition'] ?? $gloss;

        if ($myanmar === null || $definition === null) {
            return null;
        }

        $example = $shaped['example']
            ?? HarvestReader::text($row, ['example', 'example_en', 'usage'], 1000);
        $partOfSpeech = $shaped['part_of_speech']
            ?? HarvestCategories::partOfSpeech(implode(' ', array_filter([$extract, $word])));
        $category = $shaped['category']
            ?? HarvestCategories::dictionary(implode(' ', array_filter([$word, $definition, $extract])));
        $synonyms = HarvestReader::list($row, ['synonyms', 'synonym'], 10);

        if ($synonyms === [] && is_array($shaped['synonyms'] ?? null)) {
            $synonyms = HarvestReader::list($shaped, ['synonyms'], 10);
        }

        $fields = array_filter([
            'word' => $word,
            'myanmar' => $myanmar,
            'pronunciation' => HarvestReader::text($row, ['pronunciation', 'ipa', 'audio', 'phonetic'], 160),
            'part_of_speech' => $partOfSpeech,
            'definition' => $definition,
            'example' => $example,
            'example_myanmar' => $shaped['example_myanmar']
                ?? HarvestReader::text($row, ['example_myanmar', 'example_mm'], 1000),
            'category' => $category,
            'synonyms' => $synonyms === [] ? null : $synonyms,
            'keywords' => HarvestReader::list($row, ['keywords', 'tags'], 12) ?: null,
            'source' => $source->kind === HarvestSource::KIND_WIKTIONARY ? 'wiktionary' : 'harvest',
            'source_ref' => $this->sourceRef($row, $word),
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        $confidence = HarvestReader::completeness([
            'word' => $word,
            'myanmar' => $myanmar,
            'definition' => $definition,
            'part of speech' => $partOfSpeech,
            'example' => $example,
            'category' => $category,
            'pronunciation' => $fields['pronunciation'] ?? null,
            'synonyms' => $synonyms === [] ? null : $synonyms,
        ], 20, 90);

        // A gloss the model produced rather than a feed stated is the least
        // checkable kind of row there is, so it is flagged for a closer look.
        if ($shaped !== [] && ! isset($row['myanmar'])) {
            $confidence = max(15, $confidence - 20);
        }

        return HarvestDraft::make(
            externalId: (string) ($row['_external_id'] ?? HarvestDraft::id('word', $word)),
            title: $word.' · '.$myanmar,
            fields: $fields,
            raw: HarvestDraft::slice($row, ['word', 'extract', 'canonical_url', 'url', 'myanmar', 'definition']),
        )->with([
            'summary' => $partOfSpeech !== null
                ? Str::limit($partOfSpeech.'. '.$definition, 160, '…')
                : Str::limit($definition, 160, '…'),
            'source_url' => HarvestReader::url($row, ['canonical_url', 'url', 'link']) ?? $source->url,
            'license' => $source->kind === HarvestSource::KIND_WIKTIONARY ? 'CC BY-SA 4.0' : null,
            'attribution' => $source->kind === HarvestSource::KIND_WIKTIONARY ? 'Wiktionary contributors' : null,
            'confidence' => $confidence,
        ]);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function firstGloss(array $row, ?string $extract): ?string
    {
        $stated = HarvestReader::text($row, ['definition', 'meaning', 'gloss', 'desc'], 2000);

        if ($stated !== null) {
            return $stated;
        }

        if ($extract === null) {
            return null;
        }

        foreach (preg_split('/\R/u', $extract) ?: [] as $line) {
            $line = trim($line);

            if (! Str::startsWith($line, '#')) {
                continue;
            }

            $gloss = trim((string) preg_replace('/^#+\s*/u', '', $line));
            $gloss = trim((string) preg_replace('/^\*\s*/u', '', $gloss));

            // "## (US) IPA: …" is a pronunciation line dressed as a definition.
            if (mb_strlen($gloss) < 12 || preg_match('/^\(?\p{L}+\)?:/u', $gloss) === 1) {
                continue;
            }

            return Str::limit($gloss, 2000, '');
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function shape(string $word, string $text): array
    {
        $rows = $this->ai->rows($text, [
            'myanmar' => 'the natural Myanmar/Burmese translation of the word, in Burmese script, or null',
            'definition' => 'one plain English definition sentence taken from the text, or null',
            'part_of_speech' => 'noun, verb, adjective, adverb, pronoun, preposition, conjunction, interjection or null',
            'example' => 'a short English example sentence using the word, only if the text gives one, else null',
            'example_myanmar' => 'the Myanmar translation of that example, or null',
            'category' => 'one of greetings, numbers, family, food, travel, business, health, nature, everyday, verbs, general',
            'synonyms' => 'an array of up to five English synonyms stated in the text, or null',
        ], 'definition of '.$word);

        return array_map(static fn (mixed $value): mixed => is_string($value) ? trim($value) : $value, $rows[0] ?? []);
    }

    /**
     * `source_ref` is unique per source and only 64 characters, which is enough
     * for a word and its page id and nothing more.
     *
     * @param  array<string, mixed>  $row
     */
    private function sourceRef(array $row, string $word): string
    {
        $ref = HarvestReader::text($row, ['source_ref', 'id', 'pageid', '_external_id'], 80);

        return Str::limit($ref === null ? Str::slug($word) : (Str::slug($ref) ?: $ref), 64, '');
    }
}
