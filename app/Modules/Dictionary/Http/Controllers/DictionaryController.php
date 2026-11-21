<?php

namespace App\Modules\Dictionary\Http\Controllers;

use App\Modules\Dictionary\Http\Resources\DictionaryEntryDetailResource;
use App\Modules\Dictionary\Http\Resources\DictionaryEntryResource;
use App\Modules\Dictionary\Models\DictionaryEntry;
use App\Modules\Dictionary\Models\DictionaryFavorite;
use App\Modules\Dictionary\Models\DictionaryQuizResult;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DictionaryController extends Controller
{
    public function meta(Request $request): JsonResponse
    {
        $user = $request->user();

        $featured = DictionaryEntry::query()
            ->where('is_featured', true)
            ->orderBy('id')
            ->limit(3)
            ->get();

        $curatedCount = DictionaryEntry::query()->where('is_curated', true)->count();
        $poolSize = $curatedCount > 0 ? $curatedCount : DictionaryEntry::query()->count();

        $wordOfDay = DictionaryEntry::query()
            ->when($curatedCount > 0, fn (Builder $query) => $query->where('is_curated', true))
            ->orderBy('id')
            ->skip((int) (now()->dayOfYear % max(1, $poolSize)))
            ->first();

        if ($wordOfDay === null) {
            $wordOfDay = $featured->first();
        }

        $recent = DictionaryFavorite::query()
            ->with('entry')
            ->where('user_id', $user->id)
            ->latest('id')
            ->limit(5)
            ->get()
            ->map(fn (DictionaryFavorite $favorite) => $favorite->entry)
            ->filter()
            ->values();

        return response()->json([
            'categories' => collect(DictionaryEntry::CATEGORIES)
                ->map(fn (string $label, string $key) => ['key' => $key, 'label' => $label])
                ->values(),
            'word_of_day' => $wordOfDay ? $this->present($request, $wordOfDay) : null,
            'featured' => $this->presentMany($request, $featured),
            'recent' => $this->presentMany($request, $recent),
            'alphabet' => $this->alphabet(),
            'stats' => [
                'entries' => DictionaryEntry::query()->count(),
                'curated' => $curatedCount,
                'illustrated' => DictionaryEntry::query()->whereNotNull('image_path')->count(),
                'favorites' => DictionaryFavorite::query()->where('user_id', $user->id)->count(),
            ],
            'quiz' => $this->quizStats($user->id),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'category' => ['nullable', Rule::in(array_keys(DictionaryEntry::CATEGORIES))],
            'letter' => ['nullable', 'string', 'size:1', 'regex:/^[\p{L}\p{M}]$/u'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'direction' => ['nullable', Rule::in(DictionaryEntry::DIRECTIONS)],
        ]);

        $limit = (int) ($validated['limit'] ?? 50);
        $page = (int) ($validated['page'] ?? 1);
        $letter = isset($validated['letter']) ? (string) $validated['letter'] : null;
        if ($letter !== null && ! DictionaryEntry::containsMyanmar($letter)) {
            $letter = strtoupper($letter);
        }
        $usingCursor = isset($validated['before_id']);

        $query = DictionaryEntry::query();

        $term = trim((string) ($validated['q'] ?? ''));

        if ($term !== '' && ! mb_check_encoding($term, 'UTF-8')) {
            $term = mb_convert_encoding($term, 'UTF-8', 'UTF-8');
        }

        $direction = $this->resolveDirection(
            (string) ($validated['direction'] ?? 'auto'),
            $term !== '' ? $term : (string) $letter,
        );
        if ($term !== '') {
            $query->search($term, $direction);

            $needle = '%'.addcslashes($term, '%_\\').'%';
            $prefix = addcslashes($term, '%_\\').'%';

            $query->orderByRaw(match ($direction) {
                'my' => 'CASE WHEN myanmar = ? THEN 0 WHEN myanmar LIKE ? THEN 1 WHEN COALESCE(myanmar_search, \'\') LIKE ? THEN 2 ELSE 3 END',
                default => 'CASE WHEN word = ? THEN 0 WHEN word LIKE ? THEN 1 WHEN myanmar = ? THEN 2 ELSE 3 END',
            }, $direction === 'my' ? [$term, $prefix, $needle] : [$term, $prefix, $term]);
        }
        if (! empty($validated['category'])) {
            $query->where('category', $validated['category']);
        }
        if ($letter !== null) {
            $query->where($direction === 'my' ? 'myanmar' : 'word', 'like', $letter.'%');
        }
        if ($usingCursor) {
            $query->where('id', '<', (int) $validated['before_id'])->orderByDesc('id');
        } else {
            $query->orderBy($direction === 'my' && $term === '' ? 'myanmar' : 'word')->orderBy('id');
        }

        $total = (clone $query)->count();
        $rows = $usingCursor
            ? $query->limit($limit)->get()
            : $query->forPage($page, $limit)->get();

        return response()->json([
            'data' => $this->presentMany($request, $rows),
            'count' => $rows->count(),
            'query' => $term !== '' ? $term : null,
            'letter' => $letter,
            'direction' => $direction,
            'meta' => [
                'total' => $total,
                'page' => $usingCursor ? 1 : $page,
                'limit' => $limit,
                'returned' => $rows->count(),
                'has_more' => $usingCursor
                    ? $rows->count() === $limit
                    : ($page * $limit) < $total,
            ],
        ]);
    }

    public function suggest(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['required', 'string', 'max:80'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:20'],
            'direction' => ['nullable', Rule::in(DictionaryEntry::DIRECTIONS)],
        ]);

        $term = trim((string) $validated['q']);

        if (! mb_check_encoding($term, 'UTF-8')) {
            $term = mb_convert_encoding($term, 'UTF-8', 'UTF-8');
        }

        $limit = (int) ($validated['limit'] ?? 8);
        $direction = $this->resolveDirection((string) ($validated['direction'] ?? 'auto'), $term);

        if ($term === '') {
            return response()->json(['data' => [], 'direction' => $direction]);
        }

        $prefix = addcslashes($term, '%_\\').'%';

        $rows = DictionaryEntry::query()
            ->search($term, $direction)
            ->orderByRaw(
                $direction === 'my'
                    ? 'CASE WHEN myanmar = ? THEN 0 WHEN myanmar LIKE ? THEN 1 ELSE 2 END'
                    : 'CASE WHEN word = ? THEN 0 WHEN word LIKE ? THEN 1 ELSE 2 END',
                [$term, $prefix],
            )
            ->orderByDesc('is_curated')
            ->orderBy('word')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => $rows->map(fn (DictionaryEntry $entry) => [
                'id' => $entry->id,
                'word' => $entry->word,
                'myanmar' => $entry->myanmar,
                'category' => $entry->category,
                'source' => $entry->source ?? 'atutu',
                'is_curated' => (bool) $entry->is_curated,
            ])->values(),
            'direction' => $direction,
        ]);
    }

    public function show(Request $request, DictionaryEntry $entry): JsonResponse
    {
        $entry->setAttribute('is_favorite', $this->favoriteIds($request)->contains($entry->id));

        return response()->json([
            'entry' => (new DictionaryEntryDetailResource($entry))->resolve($request),
            'related' => $this->presentMany($request, $this->relatedEntries($entry)),
            'neighbors' => $this->neighbors($entry),
        ]);
    }

    public function favorites(Request $request): JsonResponse
    {
        $rows = DictionaryFavorite::query()
            ->with('entry')
            ->where('user_id', $request->user()->id)
            ->latest('id')
            ->get()
            ->map(fn (DictionaryFavorite $favorite) => $favorite->entry)
            ->filter()
            ->values();

        return response()->json([
            'data' => $this->presentMany($request, $rows),
            'count' => $rows->count(),
        ]);
    }

    public function toggleFavorite(Request $request, DictionaryEntry $entry): JsonResponse
    {
        $user = $request->user();

        $favorite = DictionaryFavorite::query()
            ->where('user_id', $user->id)
            ->where('dictionary_entry_id', $entry->id)
            ->first();

        if ($favorite === null) {
            DictionaryFavorite::query()->create([
                'user_id' => $user->id,
                'dictionary_entry_id' => $entry->id,
            ]);
            $active = true;
        } else {
            $favorite->delete();
            $active = false;
        }

        return response()->json([
            'favorited' => $active,
            'entry' => $this->present($request, $entry),
        ]);
    }

    public function quiz(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:10'],
            'category' => ['nullable', Rule::in(array_keys(DictionaryEntry::CATEGORIES))],
            'direction' => ['nullable', Rule::in(['en', 'my'])],
        ]);

        $limit = (int) ($validated['limit'] ?? 5);
        $direction = (string) ($validated['direction'] ?? 'en');
        $labelColumn = $direction === 'my' ? 'word' : 'myanmar';

        $base = DictionaryEntry::query()
            ->whereNotNull($labelColumn)
            ->where($labelColumn, '<>', '');

        if (! empty($validated['category'])) {
            $base->where('category', $validated['category']);
        }

        $pool = (clone $base)->inRandomOrder()->limit($limit)->get();
        $candidates = (clone $base)->inRandomOrder()->limit(200)->get();

        if ($pool->count() < 2) {
            return response()->json([
                'questions' => [],
                'direction' => $direction,
                'message' => 'Not enough words to build a quiz yet.',
            ]);
        }

        $questions = [];
        foreach ($pool as $question) {
            $answer = trim((string) $question->{$labelColumn});

            if ($answer === '') {
                continue;
            }

            $seen = [mb_strtolower($answer) => true];
            $options = [];

            $addOption = function (DictionaryEntry $candidate) use (&$seen, &$options, $question, $labelColumn): bool {
                if ($candidate->id === $question->id) {
                    return false;
                }

                $label = trim((string) $candidate->{$labelColumn});
                $key = mb_strtolower($label);

                if ($label === '' || isset($seen[$key])) {
                    return false;
                }

                $seen[$key] = true;
                $options[] = ['id' => $candidate->id, 'label' => $label];

                return count($options) === 3;
            };

            $ranked = $candidates
                ->where('id', '!=', $question->id)
                ->sortByDesc(fn (DictionaryEntry $candidate) => ($candidate->category === $question->category ? 2 : 0)
                    + ($candidate->part_of_speech === $question->part_of_speech ? 1 : 0))
                ->values();

            foreach ($ranked as $candidate) {
                if ($addOption($candidate)) {
                    break;
                }
            }

            if (count($options) < 3) {
                foreach ((clone $base)->inRandomOrder()->limit(200)->get() as $candidate) {
                    if ($addOption($candidate)) {
                        break;
                    }
                }
            }

            if (count($options) < 2) {
                continue;
            }

            $options[] = ['id' => $question->id, 'label' => $answer];
            shuffle($options);

            $questions[] = [
                'entry_id' => $question->id,
                'word' => $question->word,
                'myanmar' => $question->myanmar,
                'prompt' => $direction === 'my' ? $question->myanmar : $question->word,
                'prompt_language' => $direction,
                'pronunciation' => $question->pronunciation,
                'category' => $question->category,
                'options' => $options,
                'answer_id' => $question->id,
            ];
        }

        return response()->json([
            'questions' => $questions,
            'direction' => $direction,
        ]);
    }

    public function submitQuizResult(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'score' => ['required', 'integer', 'min:0', 'lte:total'],
            'total' => ['required', 'integer', 'min:1', 'max:10'],
            'category' => ['nullable', Rule::in(array_keys(DictionaryEntry::CATEGORIES))],
        ]);

        $result = DictionaryQuizResult::query()->create([
            'user_id' => $request->user()->id,
            'score' => (int) $validated['score'],
            'total' => (int) $validated['total'],
            'category' => $validated['category'] ?? null,
        ]);

        return response()->json([
            'result' => [
                'id' => $result->id,
                'score' => $result->score,
                'total' => $result->total,
                'category' => $result->category,
                'created_at' => $result->created_at?->toIso8601String(),
            ],
            'quiz' => $this->quizStats($request->user()->id),
        ], 201);
    }

    public function quizHistory(Request $request): JsonResponse
    {
        $rows = DictionaryQuizResult::query()
            ->where('user_id', $request->user()->id)
            ->latest('id')
            ->limit(20)
            ->get()
            ->map(fn (DictionaryQuizResult $result) => [
                'id' => $result->id,
                'score' => $result->score,
                'total' => $result->total,
                'category' => $result->category,
                'category_label' => $result->category !== null
                    ? (DictionaryEntry::CATEGORIES[$result->category] ?? ucfirst($result->category))
                    : null,
                'created_at' => $result->created_at?->toIso8601String(),
            ])
            ->values();

        return response()->json([
            'data' => $rows,
            'quiz' => $this->quizStats($request->user()->id),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function quizStats(int $userId): array
    {
        $base = DictionaryQuizResult::query()->where('user_id', $userId);

        $best = (clone $base)
            ->orderByDesc('score')
            ->orderByDesc('total')
            ->first();

        $days = (clone $base)
            ->selectRaw('DATE(created_at) as day')
            ->groupBy('day')
            ->orderByDesc('day')
            ->limit(366)
            ->pluck('day')
            ->map(fn ($day) => (string) $day);

        $streak = 0;
        $cursor = now()->startOfDay();
        if ($days->isNotEmpty() && $days->first() === $cursor->copy()->subDay()->toDateString()) {
            $cursor->subDay();
        }
        foreach ($days as $day) {
            if ($day !== $cursor->toDateString()) {
                break;
            }
            $streak++;
            $cursor->subDay();
        }

        return [
            'played' => (clone $base)->count(),
            'best' => $best ? ['score' => $best->score, 'total' => $best->total] : null,
            'streak' => $streak,
        ];
    }

    /**
     * @return \Illuminate\Support\Collection<int, DictionaryEntry>
     */
    private function relatedEntries(DictionaryEntry $entry)
    {
        $synonyms = $entry->synonyms ?? [];

        $related = DictionaryEntry::query()
            ->where('id', '!=', $entry->id)
            ->where(function (Builder $query) use ($entry, $synonyms) {
                if ($synonyms !== []) {
                    $query->whereIn('word', $synonyms);
                }
                $query->orWhereJsonContains('synonyms', $entry->word);
            })
            ->orderBy('word')
            ->limit(6)
            ->get();

        if ($related->count() < 6) {
            $related = $related->concat(
                DictionaryEntry::query()
                    ->where('category', $entry->category)
                    ->where('id', '!=', $entry->id)
                    ->whereNotIn('id', $related->modelKeys())
                    ->orderBy('word')
                    ->limit(6 - $related->count())
                    ->get(),
            );
        }

        return $related;
    }

    /**
     * @return array{previous: array<string, mixed>|null, next: array<string, mixed>|null}
     */
    private function neighbors(DictionaryEntry $entry): array
    {
        $summary = fn (?DictionaryEntry $row) => $row === null ? null : [
            'id' => $row->id,
            'word' => $row->word,
            'myanmar' => $row->myanmar,
        ];

        $next = DictionaryEntry::query()
            ->where(function (Builder $query) use ($entry) {
                $query->where('word', '>', $entry->word)
                    ->orWhere(function (Builder $tie) use ($entry) {
                        $tie->where('word', $entry->word)->where('id', '>', $entry->id);
                    });
            })
            ->orderBy('word')
            ->orderBy('id')
            ->first();

        $previous = DictionaryEntry::query()
            ->where(function (Builder $query) use ($entry) {
                $query->where('word', '<', $entry->word)
                    ->orWhere(function (Builder $tie) use ($entry) {
                        $tie->where('word', $entry->word)->where('id', '<', $entry->id);
                    });
            })
            ->orderByDesc('word')
            ->orderByDesc('id')
            ->first();

        return ['previous' => $summary($previous), 'next' => $summary($next)];
    }

    /**
     * @return array{en: list<array{letter: string, count: int}>, my: list<array{letter: string, count: int}>}
     */
    private function alphabet(): array
    {
        return Cache::remember('dictionary:alphabet', now()->addMinutes(10), function () {
            $initials = function (string $column): array {
                $rows = DB::table('dictionary_entries')
                    ->selectRaw("SUBSTR({$column}, 1, 1) as initial, COUNT(*) as total")
                    ->whereNotNull($column)
                    ->where($column, '<>', '')
                    ->groupBy('initial')
                    ->get();

                $buckets = [];

                foreach ($rows as $row) {
                    $initial = (string) $row->initial;

                    if (preg_match('/^[A-Za-z]$/', $initial)) {
                        $letter = strtoupper($initial);
                    } elseif (preg_match('/^[\x{1000}-\x{102A}]$/u', $initial)) {
                        $letter = $initial;
                    } else {
                        continue;
                    }

                    $buckets[$letter] = ($buckets[$letter] ?? 0) + (int) $row->total;
                }

                ksort($buckets, SORT_STRING);

                return collect($buckets)
                    ->map(fn (int $count, string $letter) => ['letter' => $letter, 'count' => $count])
                    ->values()
                    ->all();
            };

            return [
                'en' => $initials('word'),
                'my' => $initials('myanmar'),
            ];
        });
    }

    private function resolveDirection(string $direction, string $signal = ''): string
    {
        if ($direction === 'en' || $direction === 'my') {
            return $direction;
        }

        return DictionaryEntry::containsMyanmar($signal) ? 'my' : 'en';
    }

    /**
     * @param  iterable<int, DictionaryEntry>  $entries
     * @return list<array<string, mixed>>
     */
    private function presentMany(Request $request, iterable $entries): array
    {
        $favoriteIds = $this->favoriteIds($request);

        return collect($entries)
            ->map(function (DictionaryEntry $entry) use ($favoriteIds) {
                $entry->setAttribute('is_favorite', $favoriteIds->contains($entry->id));

                return $entry;
            })
            ->pipe(fn ($rows) => DictionaryEntryResource::collection($rows->values())->resolve($request));
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Request $request, DictionaryEntry $entry): array
    {
        $entry->setAttribute('is_favorite', $this->favoriteIds($request)->contains($entry->id));

        return (new DictionaryEntryResource($entry))->resolve($request);
    }

    /**
     * @return \Illuminate\Support\Collection<int, int>
     */
    private function favoriteIds(Request $request)
    {
        return DictionaryFavorite::query()
            ->where('user_id', $request->user()->id)
            ->pluck('dictionary_entry_id')
            ->map(fn ($id) => (int) $id);
    }
}
