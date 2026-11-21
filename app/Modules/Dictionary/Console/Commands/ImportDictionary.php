<?php

namespace App\Modules\Dictionary\Console\Commands;

use App\Modules\Dictionary\Models\DictionaryEntry;
use App\Modules\Dictionary\Support\DictionaryImageStorage;
use App\Modules\Dictionary\Support\ZawgyiConverter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PDO;

class ImportDictionary extends Command
{
    protected $signature = 'dictionary:import
        {--source=both : engmyan, ornagai or both}
        {--engmyan= : Path to the EngMyanDictionary SQLite database}
        {--ornagai-en= : Path to ornagai_en.tab}
        {--ornagai-mm= : Path to ornagai_mm.tab}
        {--download : Download missing source files from GitHub}
        {--no-images : Skip EngMyan illustrations}
        {--fresh : Remove previously imported (non-curated) entries first}
        {--limit=0 : Import at most this many EngMyan rows (0 = all)}';

    protected $description = 'Import the full EngMyanDictionary and Ornagai V2 English–Myanmar datasets';

    private DictionaryImageStorage $images;

    /**
     * @var array<string, array<string, mixed>>
     */
    private array $index = [];

    /**
     * @var array<string, array{path: string, mime: string}>
     */
    private array $imageMap = [];

    private int $created = 0;

    private int $updated = 0;

    private int $skipped = 0;

    private int $imagesStored = 0;

    public function handle(): int
    {
        $this->images = app(DictionaryImageStorage::class);

        $source = strtolower((string) $this->option('source'));

        if (! in_array($source, ['both', 'engmyan', 'ornagai'], true)) {
            $this->error('The --source option must be one of: both, engmyan, ornagai.');

            return self::FAILURE;
        }

        if ($this->option('fresh')) {
            $deleted = DB::table('dictionary_entries')
                ->where('is_curated', false)
                ->whereNotIn('source', ['atutu'])
                ->delete();

            $this->warn("Removed {$deleted} previously imported entries.");
        }

        if ($source !== 'ornagai') {
            $path = $this->resolveSource(
                $this->option('engmyan'),
                'dictionary.db',
                'https://raw.githubusercontent.com/soeminnminn/EngMyanDictionary/master/app/src/main/assets/database/dictionary.db',
            );

            if ($path === null) {
                $this->warn('EngMyanDictionary database not found; skipping English–Myanmar import.');
            } else {
                $this->importEngMyan($path);
            }
        }

        if ($source !== 'engmyan') {
            $enPath = $this->resolveSource(
                $this->option('ornagai-en'),
                'ornagai_en.tab',
                'https://raw.githubusercontent.com/saturngod/ornagai-V2/master/shell/ornagai_en.tab',
            );

            $mmPath = $this->resolveSource(
                $this->option('ornagai-mm'),
                'ornagai_mm.tab',
                'https://raw.githubusercontent.com/saturngod/ornagai-V2/master/shell/ornagai_mm.tab',
            );

            if ($enPath !== null) {
                $this->importOrnagaiEnglish($enPath);
            } else {
                $this->warn('Ornagai English TSV not found; skipping English definitions.');
            }

            if ($mmPath !== null) {
                $this->importOrnagaiMyanmar($mmPath);
            } else {
                $this->warn('Ornagai Myanmar TSV not found; skipping Myanmar→English senses.');
            }
        }

        Cache::forget('dictionary:alphabet');

        $this->newLine();
        $this->info(sprintf(
            'Dictionary import finished: %d created, %d updated, %d skipped, %d images stored.',
            $this->created,
            $this->updated,
            $this->skipped,
            $this->imagesStored,
        ));
        $this->line('Total entries: '.DB::table('dictionary_entries')->count());

        return self::SUCCESS;
    }

    private function importEngMyan(string $path): void
    {
        $this->info('Reading EngMyanDictionary: '.$path);
        $this->loadIndex();

        if (! $this->option('no-images')) {
            $this->extractImages($path);
        }

        $pdo = new PDO('sqlite:'.$path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        $limit = max(0, (int) $this->option('limit'));
        $stmt = $pdo->query(
            'SELECT _id, word, title, definition, keywords, synonym
             FROM dictionary
             ORDER BY LOWER(word), _id'
        );

        $group = null;
        $processed = 0;
        $inserts = [];

        while ($row = $stmt->fetch()) {
            $word = trim((string) ($row['word'] ?? ''));

            if ($word === '') {
                $this->skipped++;

                continue;
            }

            $key = mb_strtolower($word);

            if ($group !== null && $key !== $group['key']) {
                $this->flushEngMyanGroup($group, $inserts);
                $this->flushInserts($inserts);
                $group = null;
            }

            $group ??= [
                'key' => $key,
                'word' => $word,
                'ref' => (string) $row['_id'],
                'rows' => [],
            ];

            $group['rows'][] = $row;
            $processed++;

            if ($limit > 0 && $processed >= $limit) {
                break;
            }
        }

        if ($group !== null) {
            $this->flushEngMyanGroup($group, $inserts);
            $this->flushInserts($inserts);
        }

        $this->line('EngMyanDictionary rows processed: '.$processed);
    }

    /**
     * @param  array<string, mixed>  $group
     * @param  list<array<string, mixed>>  $inserts
     */
    private function flushEngMyanGroup(array $group, array &$inserts): void
    {
        $parts = [];
        $html = [];
        $synonyms = [];
        $keywords = [];
        $pronunciation = null;
        $positions = [];
        $myanmarSenses = [];

        foreach ($group['rows'] as $row) {
            $plain = $this->htmlToPlain((string) ($row['definition'] ?? ''));
            $senses = $this->myanmarSenses($plain);

            if ($plain !== '') {
                $parts[] = $plain;
            }

            if ((string) ($row['definition'] ?? '') !== '') {
                $html[] = (string) $row['definition'];
            }

            $synonyms = array_merge($synonyms, $this->splitList((string) ($row['synonym'] ?? ''), 20));
            $keywords = array_merge($keywords, $this->splitList((string) ($row['keywords'] ?? ''), 60));
            $myanmarSenses = array_merge($myanmarSenses, $senses);

            [$rowPronunciation, $rowPosition] = $this->parseTitle((string) ($row['title'] ?? ''));

            $pronunciation ??= $rowPronunciation;

            if ($rowPosition !== null) {
                $positions[] = $rowPosition;
            }
        }

        $myanmarSenses = array_values(array_unique(array_filter($myanmarSenses)));
        $definition = Str::limit(implode("\n\n", array_filter($parts)), 6000, '');
        $definitionHtml = implode("\n<hr>\n", array_filter($html));
        $myanmar = Str::limit(implode('; ', array_slice($myanmarSenses, 0, 4)), 250, '');
        $position = implode(', ', array_slice(array_values(array_unique($positions)), 0, 3));

        $payload = $this->buildPayload([
            'word' => $group['word'],
            'myanmar' => $myanmar !== '' ? $myanmar : $group['word'],
            'myanmar_search' => Str::limit(implode("\n", $myanmarSenses), 20000, ''),
            'pronunciation' => $pronunciation,
            'part_of_speech' => $position !== '' ? $position : null,
            'definition' => $definition !== '' ? $definition : $group['word'],
            'definition_html' => $definitionHtml !== '' ? $definitionHtml : null,
            'category' => 'general',
            'synonyms' => $synonyms,
            'keywords' => array_values(array_unique($keywords)),
            'source' => 'engmyan',
            'source_ref' => $group['ref'],
            'is_featured' => false,
            'is_curated' => false,
            'frequency' => 0,
        ]);

        $image = $this->imageMap[$group['key']] ?? null;

        if ($image !== null) {
            $payload['image_path'] = $image['path'];
            $payload['image_mime'] = $image['mime'];
        }

        $existing = $this->index[$group['key']] ?? null;

        if ($existing === null) {
            $inserts[] = $payload + $this->timestamps();

            return;
        }

        $entry = DB::table('dictionary_entries')->where('id', $existing['id'])->first();

        if ($entry === null) {
            return;
        }

        if ((bool) $entry->is_curated) {
            // Curated entries keep their hand-written meaning, examples and
            // category; the imported data only fills gaps and search indexes.
            $update = [
                'myanmar' => $entry->myanmar !== '' ? $entry->myanmar : $payload['myanmar'],
                'myanmar_search' => $this->appendLines($entry->myanmar_search, implode("\n", $myanmarSenses)),
                'pronunciation' => $entry->pronunciation ?: $payload['pronunciation'],
                'part_of_speech' => $entry->part_of_speech ?: $payload['part_of_speech'],
                'definition_html' => $entry->definition_html ?: $payload['definition_html'],
                'keywords' => $this->mergeJsonList($entry->keywords, $this->decodeList($payload['keywords'])),
                'synonyms' => $this->mergeJsonList($entry->synonyms, $this->decodeList($payload['synonyms'])),
                'image_path' => $entry->image_path ?: $payload['image_path'],
                'image_mime' => $entry->image_mime ?: $payload['image_mime'],
                'updated_at' => now(),
            ];

            DB::table('dictionary_entries')->where('id', $entry->id)->update($update);
            $this->updated++;

            return;
        }

        $update = [
            'word' => $payload['word'],
            'myanmar' => $payload['myanmar'],
            'myanmar_search' => $this->appendLines($entry->myanmar_search, $payload['myanmar_search']),
            'pronunciation' => $payload['pronunciation'] ?: $entry->pronunciation,
            'part_of_speech' => $payload['part_of_speech'] ?: $entry->part_of_speech,
            'definition' => $payload['definition'],
            'definition_html' => $payload['definition_html'],
            'category' => $entry->category === 'everyday' ? 'general' : $entry->category,
            'synonyms' => $this->mergeJsonList($entry->synonyms, $this->decodeList($payload['synonyms'])),
            'keywords' => $this->mergeJsonList($entry->keywords, $this->decodeList($payload['keywords'])),
            'source' => 'engmyan',
            'image_path' => $entry->image_path ?: $payload['image_path'],
            'image_mime' => $entry->image_mime ?: $payload['image_mime'],
            'updated_at' => now(),
        ];

        DB::table('dictionary_entries')->where('id', $entry->id)->update($update);
        $this->updated++;
    }

    private function extractImages(string $databasePath): void
    {
        $this->info('Extracting EngMyanDictionary illustrations…');

        $pdo = new PDO('sqlite:'.$databasePath);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        $stmt = $pdo->query(
            "SELECT word, picture FROM dictionary WHERE picture IS NOT NULL AND picture != ''"
        );

        while ($row = $stmt->fetch()) {
            $key = mb_strtolower(trim((string) ($row['word'] ?? '')));

            if ($key === '' || isset($this->imageMap[$key])) {
                continue;
            }

            $stored = $this->images->storeDataUri((string) $row['picture']);

            if ($stored !== null) {
                $this->imageMap[$key] = $stored;
                $this->imagesStored++;
            }
        }

        $this->line('Illustrations extracted: '.$this->imagesStored);
    }

    private function importOrnagaiEnglish(string $path): void
    {
        $this->info('Reading Ornagai English TSV: '.$path);
        $this->loadIndex();

        $handle = fopen($path, 'rb');

        if ($handle === false) {
            $this->warn('Could not open '.$path);

            return;
        }

        $groups = [];
        $lineNumber = 0;

        while (($line = fgets($handle)) !== false) {
            $lineNumber++;
            $line = rtrim($line, "\r\n");

            if ($lineNumber === 1) {
                $line = preg_replace('/^\xEF\xBB\xBF/', '', $line) ?? $line;
            }

            if (trim($line) === '') {
                continue;
            }

            [$word, $rest] = array_pad(explode("\t", $line, 2), 2, '');

            if (trim($word) === '' || ! str_contains($rest, '\\n')) {
                $this->skipped++;

                continue;
            }

            [$state, $definition] = explode('\\n', $rest, 2);
            $definition = $this->normaliseMyanmar($definition);

            if ($definition === '') {
                $this->skipped++;

                continue;
            }

            $key = mb_strtolower(trim($word));
            $groups[$key] ??= ['word' => trim($word), 'positions' => [], 'senses' => [], 'ref' => 'en:'.sha1($key)];
            $groups[$key]['senses'][] = $definition;

            if (trim($state) !== '') {
                $groups[$key]['positions'][] = Str::limit(trim($state), 30, '');
            }
        }

        fclose($handle);

        $this->mergeMyanmarGroups($groups, 'ornagai', 'en');
        $this->line('Ornagai English records grouped: '.count($groups));
    }

    private function importOrnagaiMyanmar(string $path): void
    {
        $this->info('Reading Ornagai Myanmar TSV: '.$path);
        $this->loadIndex();

        $handle = fopen($path, 'rb');

        if ($handle === false) {
            $this->warn('Could not open '.$path);

            return;
        }

        $groups = [];
        $lineNumber = 0;

        while (($line = fgets($handle)) !== false) {
            $lineNumber++;
            $line = rtrim($line, "\r\n");

            if ($lineNumber === 1) {
                $line = preg_replace('/^\xEF\xBB\xBF/', '', $line) ?? $line;
            }

            if (trim($line) === '') {
                continue;
            }

            [$myanmar, $rest] = array_pad(explode("\t", $line, 2), 2, '');

            if (trim($myanmar) === '' || ! str_contains($rest, '\\n')) {
                $this->skipped++;

                continue;
            }

            [$word, $state] = explode('\\n', $rest, 2);
            $word = trim($word);

            if ($word === '') {
                $this->skipped++;

                continue;
            }

            $sense = $this->normaliseMyanmar($myanmar);

            if ($sense === '') {
                continue;
            }

            $key = mb_strtolower($word);
            $groups[$key] ??= ['word' => $word, 'positions' => [], 'senses' => [], 'ref' => 'mm:'.sha1($key)];
            $groups[$key]['senses'][] = $sense;

            if (trim($state) !== '') {
                $groups[$key]['positions'][] = Str::limit(trim($state), 30, '');
            }
        }

        fclose($handle);

        $this->mergeMyanmarGroups($groups, 'ornagai', 'mm');
        $this->line('Ornagai Myanmar records grouped: '.count($groups));
    }

    /**
     * @param  array<string, array{word: string, positions: list<string>, senses: list<string>, ref: string}>  $groups
     */
    private function mergeMyanmarGroups(array $groups, string $source, string $direction): void
    {
        $inserts = [];
        $updates = [];
        $bar = $this->output->createProgressBar(count($groups));
        $bar->start();

        foreach ($groups as $key => $group) {
            $senses = array_values(array_unique(array_filter($group['senses'])));
            $myanmar = Str::limit(implode('; ', array_slice($senses, 0, 4)), 250, '');
            $search = Str::limit(implode("\n", $senses), 20000, '');
            $position = implode(', ', array_slice(array_values(array_unique($group['positions'])), 0, 3));

            $existing = $this->index[$key] ?? null;

            if ($existing === null) {
                $inserts[] = $this->buildPayload([
                    'word' => $group['word'],
                    'myanmar' => $myanmar !== '' ? $myanmar : $group['word'],
                    'myanmar_search' => $search,
                    'pronunciation' => null,
                    'part_of_speech' => $position !== '' ? $position : null,
                    'definition' => Str::limit(implode("\n", $senses), 6000, '') ?: $group['word'],
                    'definition_html' => null,
                    'category' => 'general',
                    'synonyms' => [],
                    'keywords' => [],
                    'source' => $source,
                    'source_ref' => $group['ref'],
                    'is_featured' => false,
                    'is_curated' => false,
                    'frequency' => 0,
                ]) + $this->timestamps();

                if (count($inserts) >= 500) {
                    $this->flushInserts($inserts);
                }

                $bar->advance();

                continue;
            }

            $currentSearch = (string) ($existing['myanmar_search'] ?? '');

            if ($search !== '' && ! str_contains($currentSearch, $senses[0] ?? '')) {
                $updates[] = [
                    'id' => $existing['id'],
                    'values' => [
                        'myanmar' => ($existing['myanmar'] ?? '') !== '' ? $existing['myanmar'] : $myanmar,
                        'myanmar_search' => $this->appendLines($currentSearch, $search),
                        'part_of_speech' => ($existing['part_of_speech'] ?? null) ?: ($position !== '' ? $position : null),
                        'updated_at' => now(),
                    ],
                ];
            }

            if (count($updates) >= 500) {
                $this->flushUpdates($updates);
            }

            $bar->advance();
        }

        $this->flushInserts($inserts);
        $this->flushUpdates($updates);

        $bar->finish();
        $this->newLine();
    }

    private function loadIndex(): void
    {
        $this->index = [];

        $rows = DB::table('dictionary_entries')
            ->select([
                'id',
                'word',
                'myanmar',
                'myanmar_search',
                'keywords',
                'synonyms',
                'part_of_speech',
                'source',
                'source_ref',
                'is_curated',
                'image_path',
                'is_featured',
                'category',
            ])
            ->orderBy('id')
            ->cursor();

        foreach ($rows as $row) {
            $key = mb_strtolower(trim((string) $row->word));

            if ($key !== '' && ! isset($this->index[$key])) {
                $this->index[$key] = (array) $row;
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $inserts
     */
    private function flushInserts(array &$inserts): void
    {
        if ($inserts === []) {
            return;
        }

        foreach (array_chunk($inserts, 500) as $chunk) {
            DB::table('dictionary_entries')->insert($chunk);
            $this->created += count($chunk);
        }

        $inserts = [];
    }

    /**
     * @param  list<array{id: int, values: array<string, mixed>}>  $updates
     */
    private function flushUpdates(array &$updates): void
    {
        if ($updates === []) {
            return;
        }

        foreach (array_chunk($updates, 500) as $chunk) {
            DB::transaction(function () use ($chunk): void {
                foreach ($chunk as $row) {
                    DB::table('dictionary_entries')->where('id', $row['id'])->update($row['values']);
                }
            });

            $this->updated += count($chunk);
        }

        $updates = [];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function buildPayload(array $payload): array
    {
        return [
            'word' => Str::limit((string) $payload['word'], 120, ''),
            'myanmar' => Str::limit((string) $payload['myanmar'], 255, ''),
            'myanmar_search' => $payload['myanmar_search'] ?? null,
            'pronunciation' => $payload['pronunciation'] !== null
                ? Str::limit((string) $payload['pronunciation'], 160, '')
                : null,
            'part_of_speech' => $payload['part_of_speech'] !== null
                ? Str::limit((string) $payload['part_of_speech'], 40, '')
                : null,
            'definition' => (string) $payload['definition'],
            'definition_html' => $payload['definition_html'],
            'example' => null,
            'example_myanmar' => null,
            'category' => $payload['category'],
            'synonyms' => $payload['synonyms'] === [] ? null : json_encode(array_values($payload['synonyms']), JSON_UNESCAPED_UNICODE),
            'keywords' => $payload['keywords'] === [] ? null : json_encode(array_values($payload['keywords']), JSON_UNESCAPED_UNICODE),
            'source' => Str::limit((string) $payload['source'], 24, ''),
            'source_ref' => $payload['source_ref'] !== null
                ? Str::limit((string) $payload['source_ref'], 64, '')
                : null,
            'image_path' => $payload['image_path'] ?? null,
            'image_mime' => $payload['image_mime'] ?? null,
            'is_featured' => (bool) ($payload['is_featured'] ?? false),
            'frequency' => (int) ($payload['frequency'] ?? 0),
            'is_curated' => (bool) ($payload['is_curated'] ?? false),
        ];
    }

    /**
     * @return array{created_at: string, updated_at: string}
     */
    private function timestamps(): array
    {
        return [
            'created_at' => now()->toDateTimeString(),
            'updated_at' => now()->toDateTimeString(),
        ];
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function parseTitle(string $title): array
    {
        $pronunciation = null;

        if (preg_match('~/([^/]{1,80})/~u', $title, $matches) === 1) {
            $pronunciation = trim($matches[1]);
        }

        $map = [
            'def art' => 'article',
            'phr v' => 'phrasal verb',
            'phr' => 'phrase',
            'n' => 'noun',
            'v' => 'verb',
            'adj' => 'adjective',
            'adv' => 'adverb',
            'prep' => 'preposition',
            'conj' => 'conjunction',
            'pron' => 'pronoun',
            'det' => 'determiner',
            'interj' => 'interjection',
            'num' => 'numeral',
            'art' => 'article',
            'aux' => 'auxiliary verb',
            'abbr' => 'abbreviation',
            'suff' => 'suffix',
            'pref' => 'prefix',
            'symb' => 'symbol',
            'modal' => 'modal verb',
        ];

        $position = null;

        foreach ($map as $token => $label) {
            $pattern = '/(?<![a-z])'.preg_quote($token, '/').'(?![a-z])/i';

            if (preg_match($pattern, $title) === 1) {
                $position = $label;

                break;
            }
        }

        return [$pronunciation, $position];
    }

    private function htmlToPlain(string $html): string
    {
        $text = preg_replace('/<br\s*\/?>/i', "\n", $html) ?? $html;
        $text = preg_replace('/<\/p>/i', "\n", $text) ?? $text;
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\xC2\xA0", ' ', $text);
        $text = preg_replace('/[ \t]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/\n{3,}/u', "\n\n", $text) ?? $text;

        return trim($text);
    }

    /**
     * @return list<string>
     */
    private function myanmarSenses(string $plain): array
    {
        $lines = explode("\n", $plain);

        if (count($lines) > 1) {
            array_shift($lines);
        }

        $body = implode("\n", $lines) !== '' ? implode("\n", $lines) : $plain;
        $parts = preg_split('/(?<=။)\s*/u', $body) ?: [$body];
        $senses = [];

        foreach ($parts as $part) {
            $part = trim($part);

            if ($part === '' || ! DictionaryEntry::containsMyanmar($part)) {
                continue;
            }

            $part = preg_replace('/^[^\x{1000}-\x{109F}]+/u', '', $part) ?? $part;
            $part = preg_replace('/^[\s\d၀-၉]+[။.)]\s*/u', '', $part) ?? $part;
            $part = Str::limit($part, 500, '');

            if ($part !== '') {
                $senses[] = $part;
            }
        }

        if ($senses === []) {
            $fallback = preg_match_all('/[\x{1000}-\x{109F}][^\n]*/u', $body, $matches) > 0
                ? array_map(fn (string $line) => trim($line), $matches[0])
                : [];

            $senses = array_values(array_filter($fallback));
        }

        return array_slice(array_values(array_unique($senses)), 0, 12);
    }

    private function normaliseMyanmar(string $text): string
    {
        $text = ZawgyiConverter::toUnicode($text);
        $text = str_replace(['|', "\u{200B}", "\u{200C}", "\u{200D}", "\u{FEFF}"], '', $text);
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return trim($text);
    }

    /**
     * @return list<string>
     */
    private function splitList(string $value, int $limit): array
    {
        $items = preg_split('/[\r\n,|]+/', $value) ?: [];

        return array_slice(array_values(array_unique(array_filter(
            array_map(fn (string $item) => trim($item), $items),
            fn (string $item) => $item !== '',
        ))), 0, $limit);
    }

    private function appendLines(?string $existing, ?string $incoming): ?string
    {
        $existing = trim((string) $existing);
        $incoming = trim((string) $incoming);

        if ($incoming === '') {
            return $existing !== '' ? $existing : null;
        }

        if ($existing === '') {
            return $incoming;
        }

        $lines = preg_split('/\r\n|\r|\n/', $existing) ?: [];
        $seen = array_filter(array_map('trim', $lines));
        $additions = [];

        foreach (preg_split('/\r\n|\r|\n/', $incoming) ?: [] as $line) {
            $line = trim($line);

            if ($line !== '' && ! in_array($line, $seen, true) && ! in_array($line, $additions, true)) {
                $additions[] = $line;
            }
        }

        if ($additions === []) {
            return $existing;
        }

        return Str::limit($existing."\n".implode("\n", $additions), 20000, '');
    }

    /**
     * @param  list<string>  $additions
     */
    /**
     * @return list<string>
     */
    private function decodeList(?string $json): array
    {
        $decoded = json_decode((string) $json, true);

        return is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
    }

    private function mergeJsonList(?string $existingJson, array $additions): ?string
    {
        $existing = json_decode((string) $existingJson, true);
        $existing = is_array($existing) ? $existing : [];
        $merged = array_slice(array_values(array_unique(array_filter(
            array_merge($existing, $additions),
            fn ($item) => is_string($item) && trim($item) !== '',
        ))), 0, 60);

        return $merged === [] ? null : json_encode($merged, JSON_UNESCAPED_UNICODE);
    }

    private function resolveSource(mixed $option, string $filename, string $url): ?string
    {
        $path = is_string($option) && trim($option) !== '' ? trim($option) : null;

        if ($path === null) {
            $path = rtrim((string) config('atutu.dictionary.source_dir', storage_path('app/dictionary-source')), '/').'/'.$filename;
        }

        if (is_file($path)) {
            return $path;
        }

        if (! $this->option('download')) {
            return null;
        }

        File::ensureDirectoryExists(dirname($path));

        $this->info('Downloading '.$url);

        $temporary = $path.'.tmp';

        try {
            Http::withOptions(['sink' => $temporary])
                ->timeout(900)
                ->get($url)
                ->throw();

            File::move($temporary, $path);
        } catch (\Throwable $exception) {
            File::delete($temporary);
            $this->warn('Download failed: '.$exception->getMessage());

            return null;
        }

        return is_file($path) ? $path : null;
    }
}
