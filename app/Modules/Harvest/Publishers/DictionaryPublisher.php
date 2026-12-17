<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Publishers;

use App\Modules\Dictionary\Models\DictionaryEntry;
use App\Modules\Harvest\Contracts\ContentPublisher;
use App\Modules\Harvest\Models\HarvestItem;
use App\Modules\Harvest\Publishers\Concerns\MapsPayload;
use App\Modules\Harvest\Support\HarvestTargets;
use App\Modules\Harvest\Support\PublishResult;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/*
 * Writing an approved word.
 *
 * `is_curated`, `frequency` and `is_featured` are Atutu's own: curation is a
 * decision, frequency is measured from what members look up, and neither is a
 * fact a dictionary feed can state. So the only source a harvester may write to is
 * the harvested one, and a word the team already wrote is left exactly as it is.
 *
 * `unique(source, source_ref)` is what makes a re-run harmless — the same Wiktionary
 * page updates the same entry, forever.
 */
final class DictionaryPublisher implements ContentPublisher
{
    use MapsPayload;

    private const FIELDS = [
        'word',
        'pronunciation',
        'part_of_speech',
        'definition',
        'definition_html',
        'example',
        'example_myanmar',
        'category',
        'synonyms',
        'keywords',
        'source_ref',
    ];

    public function target(): string
    {
        return HarvestTargets::DICTIONARY;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function findExisting(string $externalId, array $payload): ?Model
    {
        $ref = $this->string($payload, 'source_ref', 64) ?: $externalId;

        return DictionaryEntry::query()
            ->where('source', $this->source($payload))
            ->where('source_ref', $ref)
            ->first();
    }

    public function publish(HarvestItem $item): PublishResult
    {
        $payload = (array) $item->payload;
        $fields = $this->only($payload, self::FIELDS);
        $source = $this->source($payload);

        if (($fields['word'] ?? '') === '' || ($fields['definition'] ?? '') === '') {
            throw new \RuntimeException('A dictionary entry needs a word and a definition.');
        }

        $fields['word'] = $this->clip($fields['word'], 120);
        $fields['definition'] = $this->clip($fields['definition'], 2000);
        $fields['source_ref'] = $this->clip($fields['source_ref'] ?? $item->external_id, 64);

        // Somebody already answers this word in the app's own voice; the harvest
        // has nothing to add and overwriting curated text is not an approval's job.
        $curated = DictionaryEntry::query()
            ->where('is_curated', true)
            ->whereRaw('lower(word) = ?', [mb_strtolower((string) $fields['word'])])
            ->first();

        if ($curated !== null) {
            return PublishResult::skipped(
                $curated,
                'The team already curates "'.$curated->word.'", so the harvested entry was not written.'
            );
        }

        $existing = $this->findExisting((string) $item->external_id, $payload);
        $myanmar = $this->clip($payload['myanmar'] ?? null, 255);

        if ($existing instanceof DictionaryEntry) {
            // The entry is not nullable there, so an updated gloss without one is
            // an incomplete harvest; leave the row as it stands rather than blank it.
            $updates = array_filter(
                $myanmar === null ? $fields : $fields + ['myanmar' => $myanmar],
                static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== [],
            );

            $existing->fill($updates)->save();

            return PublishResult::updated($existing, 'Updated the entry for '.$existing->word.'.');
        }

        if ($myanmar === null) {
            throw new \RuntimeException('A dictionary entry needs the Myanmar word — the column is not nullable.');
        }

        $entry = DictionaryEntry::create($fields + [
            'myanmar' => $myanmar,
            'myanmar_search' => $this->searchText($myanmar, $payload),
            'source' => $source,
        ]);

        return PublishResult::created($entry, 'New entry for '.$entry->word.'.');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function source(array $payload): string
    {
        return (string) $this->clip($payload['source'] ?? 'harvest', 24);
    }

    /**
     * The search column is what a member's typed Myanmar finds against; the word
     * and the gloss are the only text a harvested row can honestly put in it.
     *
     * @param  array<string, mixed>  $payload
     */
    private function searchText(string $myanmar, array $payload): string
    {
        $parts = array_filter([
            $myanmar,
            $this->clip($payload['definition'] ?? null, 2000),
            implode(' ', (array) ($payload['synonyms'] ?? [])),
        ], static fn (string $part): bool => trim($part) !== '');

        return Str::limit(implode("\n", $parts), 20000, '');
    }
}
