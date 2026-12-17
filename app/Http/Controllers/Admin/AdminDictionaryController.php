<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Dictionary\Models\DictionaryEntry;
use App\Modules\Dictionary\Models\DictionaryFavorite;
use App\Modules\Dictionary\Models\DictionaryQuizResult;
use App\Modules\Dictionary\Support\DictionaryImageStorage;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminDictionaryController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $categoryCounts = DictionaryEntry::query()
            ->selectRaw('category, COUNT(*) as total')
            ->groupBy('category')
            ->pluck('total', 'category');

        $stats = [
            'entries' => DictionaryEntry::query()->count(),
            'featured' => DictionaryEntry::query()->where('is_featured', true)->count(),
            'categories' => DictionaryEntry::query()->distinct()->count('category'),
            'favorites' => DictionaryFavorite::query()->count(),
            'curated' => DictionaryEntry::query()->where('is_curated', true)->count(),
            'images' => DictionaryEntry::query()->whereNotNull('image_path')->count(),
            'added_today' => DictionaryEntry::query()->where('created_at', '>=', Carbon::today())->count(),
        ];

        $sourceCounts = DictionaryEntry::query()
            ->selectRaw('source, COUNT(*) as total')
            ->groupBy('source')
            ->pluck('total', 'source');

        $categoryItems = collect(DictionaryEntry::CATEGORIES)
            ->map(fn (string $label, string $key) => [
                'key' => $key,
                'label' => $label,
                'total' => (int) ($categoryCounts[$key] ?? 0),
            ])
            ->values();

        $topFavorites = DictionaryEntry::query()
            ->withCount('favorites')
            ->whereHas('favorites')
            ->orderByDesc('favorites_count')
            ->limit(5)
            ->get();

        $recentEntries = DictionaryEntry::query()
            ->latest('id')
            ->limit(8)
            ->get();

        $series = $this->dailySeries($request, 'dictionary_entries', 'created_at', 'COUNT(*)', 14);

        return view('admin.dictionary.index', compact(
            'stats',
            'categoryItems',
            'topFavorites',
            'recentEntries',
            'series',
            'sourceCounts',
        ));
    }

    public function entries(Request $request): View
    {
        $filters = $this->entryFilters($request);
        $editing = null;

        if ($request->filled('edit')) {
            $editing = DictionaryEntry::query()->find($request->integer('edit'));
        }

        $entries = $this->entryQuery($filters)
            ->paginate(100)
            ->withQueryString();

        $imageUrl = $editing?->image_path !== null
            ? app(DictionaryImageStorage::class)->url($editing->image_path)
            : null;

        $stats = [
            'total' => DictionaryEntry::query()->count(),
            'featured' => DictionaryEntry::query()->where('is_featured', true)->count(),
            'favorites' => DictionaryFavorite::query()->count(),
            'categories' => DictionaryEntry::query()->distinct()->count('category'),
            'curated' => DictionaryEntry::query()->where('is_curated', true)->count(),
            'images' => DictionaryEntry::query()->whereNotNull('image_path')->count(),
        ];

        return view('admin.dictionary.entries', compact('entries', 'editing', 'filters', 'stats', 'imageUrl'));
    }

    public function favorites(Request $request): View
    {
        $search = trim((string) $request->query('q'));

        $entries = DictionaryEntry::query()
            ->withCount('favorites')
            ->when($search !== '', fn (Builder $query) => $query->search($search))
            ->orderByDesc('favorites_count')
            ->orderBy('word')
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'total' => DictionaryFavorite::query()->count(),
            'saved_words' => DictionaryEntry::query()->whereHas('favorites')->count(),
            'members' => DictionaryFavorite::query()->distinct()->count('user_id'),
            'most_saved' => DictionaryFavorite::query()
                ->selectRaw('dictionary_entry_id, COUNT(*) as total')
                ->groupBy('dictionary_entry_id')
                ->orderByDesc('total')
                ->value('total') ?? 0,
        ];

        return view('admin.dictionary.favorites', compact('entries', 'stats', 'search'));
    }

    public function quiz(Request $request): View
    {
        $base = DictionaryQuizResult::query();

        $totals = (clone $base)
            ->selectRaw('COUNT(*) as plays, COALESCE(SUM(score), 0) as correct, COALESCE(SUM(total), 0) as questions')
            ->first();

        $plays = (int) ($totals->plays ?? 0);
        $questions = (int) ($totals->questions ?? 0);

        $stats = [
            'plays' => $plays,
            'members' => (clone $base)->distinct()->count('user_id'),
            'accuracy' => $questions > 0 ? round(((int) $totals->correct / $questions) * 100) : 0,
            'perfect' => (clone $base)->whereColumn('score', 'total')->count(),
            'today' => (clone $base)->where('created_at', '>=', Carbon::today())->count(),
        ];

        $leaderboard = DictionaryQuizResult::query()
            ->selectRaw('user_id, COUNT(*) as plays, SUM(score) as correct, SUM(total) as questions, MAX(score) as best')
            ->groupBy('user_id')
            ->orderByDesc('correct')
            ->orderByDesc('plays')
            ->limit(8)
            ->get()
            ->load('user');

        $recent = DictionaryQuizResult::query()
            ->with('user')
            ->latest('id')
            ->limit(15)
            ->get();

        $series = $this->dailySeries($request, 'dictionary_quiz_results', 'created_at', 'COUNT(*)', 14);

        return view('admin.dictionary.quiz', compact('stats', 'leaderboard', 'recent', 'series'));
    }

    public function store(Request $request, AuditLogger $audit): RedirectResponse
    {
        $validated = $this->validateEntry($request);
        unset($validated['remove_image']);
        $validated['is_curated'] = true;
        $validated['source'] = 'atutu';

        $entry = DictionaryEntry::query()->create($validated);

        $this->forgetAlphabetCache();
        $audit->log('admin.dictionary_entry_created', $request->user(), $entry, ['word' => $entry->word]);

        return redirect()
            ->route('admin.dictionary.entries')
            ->with('status', 'Dictionary entry "'.$entry->word.'" created.');
    }

    public function update(Request $request, DictionaryEntry $entry, AuditLogger $audit): RedirectResponse
    {
        $validated = $this->validateEntry($request, $entry);
        $removeImage = (bool) ($validated['remove_image'] ?? false);
        unset($validated['remove_image']);

        if ($removeImage && $entry->image_path !== null) {
            app(DictionaryImageStorage::class)->delete($entry->image_path);
            $validated['image_path'] = null;
            $validated['image_mime'] = null;
        }

        $entry->fill($validated)->save();

        $this->forgetAlphabetCache();
        $audit->log('admin.dictionary_entry_updated', $request->user(), $entry, [
            'word' => $entry->word,
            'image_removed' => $removeImage,
        ]);

        return redirect()
            ->route('admin.dictionary.entries')
            ->with('status', 'Dictionary entry "'.$entry->word.'" updated.');
    }

    public function toggleFeatured(Request $request, DictionaryEntry $entry, AuditLogger $audit): RedirectResponse
    {
        $entry->forceFill(['is_featured' => ! $entry->is_featured])->save();

        $audit->log('admin.dictionary_entry_updated', $request->user(), $entry, ['is_featured' => $entry->is_featured]);

        return back()->with('status', 'Dictionary entry "'.$entry->word.'" '.($entry->is_featured ? 'featured' : 'unfeatured').'.');
    }

    public function destroy(Request $request, DictionaryEntry $entry, AuditLogger $audit, DictionaryImageStorage $images): RedirectResponse
    {
        $word = $entry->word;
        $id = $entry->id;

        $images->delete($entry->image_path);
        $entry->delete();

        $this->forgetAlphabetCache();
        $audit->log('admin.dictionary_entry_deleted', $request->user(), null, ['dictionary_entry_id' => $id, 'word' => $word]);

        return redirect()
            ->route('admin.dictionary.entries')
            ->with('status', 'Dictionary entry "'.$word.'" deleted.');
    }

    public function bulk(Request $request, AuditLogger $audit, DictionaryImageStorage $images): RedirectResponse
    {
        $validated = $request->validate([
            'action' => ['required', Rule::in(['feature', 'unfeature', 'delete'])],
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer'],
        ]);

        $entries = DictionaryEntry::query()->whereKey($this->selectedIds($request))->get();
        $action = $validated['action'];

        foreach ($entries as $entry) {
            if ($action === 'delete') {
                $images->delete($entry->image_path);
                $entry->delete();
            } else {
                $entry->forceFill(['is_featured' => $action === 'feature'])->save();
            }
        }

        $this->forgetAlphabetCache();
        $audit->log('admin.dictionary_entries_bulk', $request->user(), null, [
            'action' => $action,
            'ids' => $entries->modelKeys(),
        ]);

        return back()->with('status', ucfirst($action).' applied to '.$entries->count().' entry(ies).');
    }

    public function duplicates(Request $request): View
    {
        $groups = DictionaryEntry::query()
            ->selectRaw('LOWER(word) as word_key, myanmar, COUNT(*) as total')
            ->groupBy('word_key', 'myanmar')
            ->havingRaw('COUNT(*) > 1')
            ->orderByDesc('total')
            ->limit(50)
            ->get()
            ->map(function ($group) {
                $group->entries = DictionaryEntry::query()
                    ->whereRaw('LOWER(word) = ?', [$group->word_key])
                    ->where('myanmar', $group->myanmar)
                    ->orderBy('id')
                    ->get();

                return $group;
            });

        $stats = [
            'groups' => $groups->count(),
            'entries' => (int) $groups->sum('total'),
        ];

        return view('admin.dictionary.duplicates', compact('groups', 'stats'));
    }

    public function export(Request $request, AuditLogger $audit): StreamedResponse
    {
        $filters = $this->entryFilters($request);

        $rows = $this->entryQuery($filters)
            ->withCount('favorites')
            ->cursor()
            ->map(fn (DictionaryEntry $entry) => [
                $entry->id,
                $entry->word,
                $entry->myanmar,
                $entry->pronunciation,
                $entry->part_of_speech,
                $entry->definition,
                $entry->example,
                $entry->example_myanmar,
                $entry->category,
                implode(', ', $entry->synonyms ?? []),
                $entry->is_featured ? 'Yes' : 'No',
                (int) $entry->favorites_count,
                $entry->source ?? 'atutu',
                implode(', ', $entry->keywords ?? []),
                (int) $entry->frequency,
                $entry->image_path !== null ? 'Yes' : 'No',
                optional($entry->updated_at)->toDateTimeString(),
            ]);

        $audit->log('admin.dictionary_exported', $request->user(), null, $filters);

        return $this->csvDownload(
            'atutu-dictionary-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Word', 'Myanmar', 'Pronunciation', 'Part of speech', 'Definition', 'Example', 'Example Myanmar', 'Category', 'Synonyms', 'Featured', 'Favorites', 'Source', 'Keywords', 'Frequency', 'Illustrated', 'Updated'],
            $rows,
        );
    }

    public function import(Request $request, AuditLogger $audit): RedirectResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:2048'],
        ]);

        $path = $request->file('file')->getRealPath();
        $handle = is_string($path) ? fopen($path, 'r') : false;

        if ($handle === false) {
            return back()->withErrors(['file' => 'The uploaded file could not be read.']);
        }

        $header = null;
        $rows = [];
        $rowNumber = 0;

        try {
            while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
                $rowNumber++;

                if ($rowNumber === 1 && isset($row[0])) {
                    $row[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $row[0]);
                }

                if ($this->csvRowIsBlank($row)) {
                    continue;
                }

                if ($header === null) {
                    $header = $this->csvHeaderMap($row);

                    continue;
                }

                if (count($rows) >= 5000) {
                    throw ValidationException::withMessages([
                        'file' => 'Imports are limited to 5,000 rows at a time.',
                    ]);
                }

                $rows[] = [$rowNumber, $row];
            }
        } finally {
            fclose($handle);
        }

        if ($header === null) {
            throw ValidationException::withMessages(['file' => 'The CSV file is empty.']);
        }

        foreach (['word', 'myanmar', 'definition'] as $required) {
            if (! isset($header[$required])) {
                throw ValidationException::withMessages([
                    'file' => 'The CSV header must include word, myanmar and definition columns.',
                ]);
            }
        }

        $created = 0;
        $updated = 0;
        $errors = [];

        foreach ($rows as [$line, $row]) {
            $word = trim((string) ($row[$header['word']] ?? ''));
            $myanmar = trim((string) ($row[$header['myanmar']] ?? ''));
            $definition = trim((string) ($row[$header['definition']] ?? ''));
            $category = trim((string) ($row[$header['category']] ?? 'everyday')) ?: 'everyday';

            if ($word === '' || $myanmar === '' || $definition === '') {
                $errors[] = 'Row '.$line.': word, myanmar and definition are required.';

                continue;
            }

            if (! array_key_exists($category, DictionaryEntry::CATEGORIES)) {
                $category = 'everyday';
            }

            $payload = [
                'word' => mb_substr($word, 0, 120),
                'myanmar' => mb_substr($myanmar, 0, 255),
                'pronunciation' => $this->csvValue($row, $header, 'pronunciation', 160),
                'part_of_speech' => $this->csvValue($row, $header, 'part_of_speech', 40),
                'definition' => $definition,
                'example' => $this->csvValue($row, $header, 'example'),
                'example_myanmar' => $this->csvValue($row, $header, 'example_myanmar'),
                'category' => $category,
                'synonyms' => $this->parseSynonyms($this->csvValue($row, $header, 'synonyms') ?? ''),
                'is_featured' => $this->csvTruthy($this->csvValue($row, $header, 'featured') ?? ''),
            ];

            $entry = DictionaryEntry::query()
                ->where('word', $payload['word'])
                ->where('myanmar', $payload['myanmar'])
                ->first();

            if ($entry !== null) {
                $entry->fill($payload)->save();
                $updated++;

                continue;
            }

            DictionaryEntry::query()->create($payload);
            $created++;
        }

        $audit->log('admin.dictionary_imported', $request->user(), null, [
            'created' => $created,
            'updated' => $updated,
            'errors' => count($errors),
        ]);

        $status = 'Imported '.$created.' new and updated '.$updated.' dictionary entries.';

        if ($errors !== []) {
            $status .= ' '.count($errors).' row(s) were skipped.';
        }

        $redirect = redirect()
            ->route('admin.dictionary.entries')
            ->with('status', $status);

        if ($errors !== []) {
            $redirect->withErrors(array_slice($errors, 0, 10));
        }

        return $redirect;
    }

    private function entryQuery(array $filters): Builder
    {
        return DictionaryEntry::query()
            ->when($filters['q'] !== '', fn (Builder $query) => $query->search($filters['q']))
            ->when($filters['category'] !== 'all', fn (Builder $query) => $query->where('category', $filters['category']))
            ->when($filters['source'] === 'curated', fn (Builder $query) => $query->where('is_curated', true))
            ->when($filters['source'] === 'image', fn (Builder $query) => $query->whereNotNull('image_path'))
            ->when(! in_array($filters['source'], ['all', 'curated', 'image'], true), fn (Builder $query) => $query->where('source', $filters['source']))
            ->when($filters['featured'] === 'featured', fn (Builder $query) => $query->where('is_featured', true))
            ->when($filters['featured'] === 'standard', fn (Builder $query) => $query->where('is_featured', false))
            ->when($filters['quality'] !== 'all', function (Builder $query) use ($filters) {
                if ($filters['quality'] === 'missing_image') {
                    $query->where(fn (Builder $inner) => $inner->whereNull('image_path')->orWhere('image_path', ''));

                    return;
                }

                if ($filters['quality'] === 'missing_definition') {
                    $query->where(fn (Builder $inner) => $inner->whereNull('definition')->orWhere('definition', ''));

                    return;
                }

                if ($filters['quality'] === 'missing_keywords') {
                    $query->whereNull('keywords');

                    return;
                }

                $column = match ($filters['quality']) {
                    'missing_example' => 'example',
                    'missing_pronunciation' => 'pronunciation',
                    'missing_pos' => 'part_of_speech',
                    'missing_synonyms' => 'synonyms',
                };

                $query->where(fn (Builder $inner) => $inner->whereNull($column)->orWhere($column, ''));
            })
            ->when($filters['sort'] === 'oldest', fn (Builder $query) => $query->orderBy('id'))
            ->when($filters['sort'] === 'word', fn (Builder $query) => $query->orderBy('word'))
            ->when($filters['sort'] === 'newest', fn (Builder $query) => $query->orderByDesc('id'));
    }

    /**
     * @return array<string, mixed>
     */
    private function validateEntry(Request $request, ?DictionaryEntry $ignore = null): array
    {
        $validated = $request->validate([
            'word' => ['required', 'string', 'max:120'],
            'myanmar' => ['required', 'string', 'max:255'],
            'pronunciation' => ['nullable', 'string', 'max:160'],
            'part_of_speech' => ['nullable', 'string', 'max:40'],
            'definition' => ['required', 'string', 'max:20000'],
            'definition_html' => ['nullable', 'string', 'max:20000'],
            'example' => ['nullable', 'string', 'max:1000'],
            'example_myanmar' => ['nullable', 'string', 'max:1000'],
            'category' => ['required', Rule::in(array_keys(DictionaryEntry::CATEGORIES))],
            'synonyms' => ['nullable', 'string', 'max:1000'],
            'keywords' => ['nullable', 'string', 'max:1000'],
            'frequency' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'is_featured' => ['nullable', 'boolean'],
            'remove_image' => ['nullable', 'boolean'],
        ]);

        $validated['word'] = trim($validated['word']);
        $validated['myanmar'] = trim($validated['myanmar']);
        $validated['definition'] = trim($validated['definition']);
        $validated['synonyms'] = $this->parseSynonyms((string) ($validated['synonyms'] ?? ''));
        $validated['is_featured'] = $request->boolean('is_featured');

        if (array_key_exists('keywords', $validated)) {
            $validated['keywords'] = $this->parseSynonyms((string) ($validated['keywords'] ?? ''));
        }

        if (array_key_exists('frequency', $validated)) {
            $validated['frequency'] = (int) ($validated['frequency'] ?? 0);
        }

        foreach (['pronunciation', 'part_of_speech', 'example', 'example_myanmar', 'definition_html'] as $field) {
            if (isset($validated[$field])) {
                $validated[$field] = trim($validated[$field]);
                $validated[$field] = $validated[$field] === '' ? null : $validated[$field];
            }
        }

        $duplicate = DictionaryEntry::query()
            ->where('word', $validated['word'])
            ->where('myanmar', $validated['myanmar'])
            ->when($ignore !== null, fn (Builder $query) => $query->where('id', '<>', $ignore->id))
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'word' => 'An entry with this word and Myanmar translation already exists.',
            ]);
        }

        return $validated;
    }

    /**
     * @return list<string>|null
     */
    private function parseSynonyms(string $value): ?array
    {
        $items = preg_split('/[\r\n,|]+/', $value) ?: [];

        $items = array_values(array_unique(array_filter(
            array_map(fn (string $item) => trim($item), $items),
            fn (string $item) => $item !== '',
        )));

        return $items === [] ? null : array_slice($items, 0, 20);
    }

    /**
     * @return array{q: string, category: string, featured: string, source: string, quality: string, sort: string}
     */
    private function entryFilters(Request $request): array
    {
        $category = (string) $request->query('category', 'all');

        if ($category !== 'all' && ! array_key_exists($category, DictionaryEntry::CATEGORIES)) {
            $category = 'all';
        }

        $featured = (string) $request->query('featured', 'all');

        if (! in_array($featured, ['all', 'featured', 'standard'], true)) {
            $featured = 'all';
        }

        $source = (string) $request->query('source', 'all');

        if (! in_array($source, ['all', 'curated', 'image', 'atutu', 'engmyan', 'ornagai'], true)) {
            $source = 'all';
        }

        $quality = (string) $request->query('quality', 'all');

        if (! in_array($quality, [
            'all',
            'missing_example',
            'missing_pronunciation',
            'missing_pos',
            'missing_synonyms',
            'missing_definition',
            'missing_keywords',
            'missing_image',
        ], true)) {
            $quality = 'all';
        }

        $sort = (string) $request->query('sort', 'newest');

        if (! in_array($sort, ['newest', 'oldest', 'word'], true)) {
            $sort = 'newest';
        }

        return [
            'q' => trim((string) $request->query('q')),
            'category' => $category,
            'featured' => $featured,
            'source' => $source,
            'quality' => $quality,
            'sort' => $sort,
        ];
    }

    /**
     * @param  list<string>  $row
     * @return array<string, int>
     */
    private function csvHeaderMap(array $row): array
    {
        $map = [];

        foreach ($row as $index => $label) {
            $key = preg_replace('/[^a-z0-9]+/', '_', strtolower(trim((string) $label))) ?? '';

            $key = match ($key) {
                'english', 'word_en' => 'word',
                'burmese', 'myanmar_translation' => 'myanmar',
                'pos', 'part_of_speech' => 'part_of_speech',
                'example_my', 'example_burmese' => 'example_myanmar',
                'synonym' => 'synonyms',
                'is_featured', 'featured' => 'featured',
                default => trim($key, '_'),
            };

            if ($key !== '') {
                $map[$key] = $index;
            }
        }

        return $map;
    }

    /**
     * @param  list<string>  $row
     */
    private function csvRowIsBlank(array $row): bool
    {
        foreach ($row as $value) {
            if (trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<string>  $row
     * @param  array<string, int>  $header
     */
    private function csvValue(array $row, array $header, string $key, ?int $limit = null): ?string
    {
        if (! isset($header[$key])) {
            return null;
        }

        $value = trim((string) ($row[$header[$key]] ?? ''));

        if ($value === '') {
            return null;
        }

        return $limit !== null ? mb_substr($value, 0, $limit) : $value;
    }

    private function csvTruthy(string $value): bool
    {
        return in_array(strtolower(trim($value)), ['1', 'yes', 'true', 'y', 'featured'], true);
    }

    private function forgetAlphabetCache(): void
    {
        Cache::forget('dictionary:alphabet');
    }
}
