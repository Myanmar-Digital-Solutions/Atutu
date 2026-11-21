<?php

namespace App\Modules\Mindfulness\Http\Controllers;

use App\Modules\Mindfulness\Http\Resources\MindfulnessItemResource;
use App\Modules\Mindfulness\Models\MeditationSession;
use App\Modules\Mindfulness\Models\MindfulnessItem;
use App\Modules\Mindfulness\Models\PadedSession;
use App\Modules\Mindfulness\Support\DhammaAiService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MindfulnessController extends Controller
{
    private const TYPE_META = [
        MindfulnessItem::TYPE_BOOK => [
            'label' => 'Dhamma books',
            'label_myanmar' => 'ဓမ္မစာအုပ်များ',
            'icon' => 'menu_book',
            'subtitle' => 'PDF books and passages to read offline',
        ],
        MindfulnessItem::TYPE_ARTICLE => [
            'label' => 'Dhamma articles',
            'label_myanmar' => 'ဓမ္မဆောင်းပါးများ',
            'icon' => 'newspaper',
            'subtitle' => 'Short teachings you can read in a few minutes',
        ],
        MindfulnessItem::TYPE_AUDIO => [
            'label' => 'MP3 talks',
            'label_myanmar' => 'တရားတော် MP3',
            'icon' => 'music_note',
            'subtitle' => 'Dhamma talks and chanting',
        ],
        MindfulnessItem::TYPE_VIDEO => [
            'label' => 'Videos',
            'label_myanmar' => 'တရားတော် ဗီဒီယို',
            'icon' => 'video',
            'subtitle' => 'Recorded Dhamma talks and guided sessions',
        ],
        MindfulnessItem::TYPE_PRACTICE => [
            'label' => 'Practice',
            'label_myanmar' => 'တရားထိုင်ခြင်း',
            'icon' => 'self_improvement',
            'subtitle' => 'Guided meditation, breathing and loving-kindness',
        ],
        MindfulnessItem::TYPE_GUIDE => [
            'label' => 'Dhamma guides',
            'label_myanmar' => 'ဓမ္မလမ်းညွှန်များ',
            'icon' => 'checklist',
            'subtitle' => 'Step-by-step guides offered by the community',
        ],
    ];

    public function meta(Request $request): JsonResponse
    {
        $counts = MindfulnessItem::query()
            ->published()
            ->selectRaw('type, COUNT(*) as aggregate')
            ->groupBy('type')
            ->pluck('aggregate', 'type');

        $topics = MindfulnessItem::query()
            ->published()
            ->selectRaw('topic, COUNT(*) as aggregate')
            ->groupBy('topic')
            ->orderByDesc('aggregate')
            ->get()
            ->map(fn ($row) => [
                'topic' => (string) $row->topic,
                'count' => (int) $row->aggregate,
            ])
            ->all();

        return response()->json([
            'types' => collect(self::TYPE_META)
                ->map(fn (array $meta, string $type) => [
                    'type' => $type,
                    ...$meta,
                    'count' => (int) ($counts[$type] ?? 0),
                ])
                ->values()
                ->all(),
            'topics' => $topics,
            'meditation' => [
                'types' => collect(MeditationSession::TYPE_META)
                    ->map(fn (array $meta, string $type) => [
                        'type' => $type,
                        ...$meta,
                    ])
                    ->values()
                    ->all(),
            ],
            'ai' => [
                'suggested_count' => count(DhammaAiService::SUGGESTED_QUESTIONS),
            ],
            'paded' => [
                'beads_per_round' => PadedSession::BEADS_PER_ROUND,
                'default_beads_per_round' => 108,
                'default_target_rounds' => 1,
                'max_target_rounds' => PadedSession::MAX_TARGET_ROUNDS,
            ],
        ]);
    }

    public function home(Request $request): JsonResponse
    {
        $featured = MindfulnessItem::query()
            ->published()
            ->withLikedBy($request->user())
            ->where('is_featured', true)
            ->orderBy('position')
            ->orderByDesc('published_at')
            ->limit(6)
            ->get();

        $types = [];

        foreach (array_keys(self::TYPE_META) as $type) {
            $count = MindfulnessItem::query()->published()->where('type', $type)->count();
            $latest = MindfulnessItem::query()
                ->published()
                ->withLikedBy($request->user())
                ->where('type', $type)
                ->orderBy('position')
                ->orderByDesc('published_at')
                ->orderByDesc('id')
                ->limit(4)
                ->get();

            $types[] = [
                'type' => $type,
                ...self::TYPE_META[$type],
                'count' => $count,
                'items' => MindfulnessItemResource::collection($latest)->resolve($request),
            ];
        }

        $total = MindfulnessItem::query()->published()->count();

        return response()->json([
            'featured' => MindfulnessItemResource::collection($featured)->resolve($request),
            'types' => $types,
            'total_items' => $total,
            'total_practice_seconds' => (int) MindfulnessItem::query()
                ->published()
                ->sum('duration_seconds'),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['nullable', Rule::in(MindfulnessItem::TYPES)],
            'topic' => ['nullable', 'string', 'max:60'],
            'q' => ['nullable', 'string', 'max:100'],
            'featured' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);
        $page = (int) ($validated['page'] ?? 1);

        $query = MindfulnessItem::query()
            ->published()
            ->withLikedBy($request->user())
            ->with('contributor:id,name,username,phone')
            ->when(isset($validated['type']), fn (Builder $query) => $query->where('type', $validated['type']))
            ->when(isset($validated['topic']) && $validated['topic'] !== '', fn (Builder $query) => $query->where('topic', $validated['topic']))
            ->when(isset($validated['q']) && trim($validated['q']) !== '', fn (Builder $query) => $query->search($validated['q']))
            ->when(array_key_exists('featured', $validated), fn (Builder $query) => $query->where('is_featured', (bool) $validated['featured']))
            ->orderBy('position')
            ->orderByDesc('published_at')
            ->orderByDesc('id');

        $total = (clone $query)->count();
        $items = $query
            ->forPage($page, $limit)
            ->get();

        return response()->json([
            'data' => MindfulnessItemResource::collection($items)->resolve($request),
            'meta' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'has_more' => $page * $limit < $total,
            ],
        ]);
    }

    public function show(Request $request, string $item): JsonResponse
    {
        $model = MindfulnessItem::query()
            ->published()
            ->withLikedBy($request->user())
            ->with('contributor:id,name,username,phone')
            ->where(function (Builder $query) use ($item): void {
                $query->where('slug', $item);
                if (ctype_digit($item)) {
                    $query->orWhere('id', (int) $item);
                }
            })
            ->firstOrFail();

        return response()->json([
            'item' => (new MindfulnessItemResource($model))->resolve($request),
            'related' => MindfulnessItemResource::collection(
                MindfulnessItem::query()
                    ->published()
                    ->where('type', $model->type)
                    ->whereKeyNot($model->id)
                    ->orderByDesc('is_featured')
                    ->orderBy('position')
                    ->limit(4)
                    ->get(),
            )->resolve($request),
        ]);
    }
}
