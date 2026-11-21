<?php

namespace App\Modules\Mindfulness\Http\Controllers;

use App\Modules\Mindfulness\Http\Resources\MindfulnessItemResource;
use App\Modules\Mindfulness\Models\MindfulnessItem;
use App\Modules\Mindfulness\Services\MindfulnessContributionService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The public side of the Dhamma library: anyone may offer a book, talk, video,
 * practice or guide, and anyone can watch their own offers move through review.
 */
class MindfulnessContributionController extends Controller
{
    /** Guides, practices and articles carry their own text; the media types point elsewhere. */
    private const WRITTEN_TYPES = [MindfulnessItem::TYPE_GUIDE, MindfulnessItem::TYPE_PRACTICE, MindfulnessItem::TYPE_ARTICLE];

    private const LINKED_TYPES = [
        MindfulnessItem::TYPE_BOOK,
        MindfulnessItem::TYPE_AUDIO,
        MindfulnessItem::TYPE_VIDEO,
    ];
    public function __construct(private readonly MindfulnessContributionService $contributions) {}

    public function meta(Request $request): JsonResponse
    {
        return response()->json([
            'enabled' => $this->contributions->enabled(),
            'require_approval' => (bool) config('atutu.mindfulness.require_approval', true),
            'reward_points' => (int) config('atutu.mindfulness.contribution_reward_points', 25),
            'types' => MindfulnessItem::TYPES,
            'written_types' => self::WRITTEN_TYPES,
            'linked_types' => self::LINKED_TYPES,
            'topics' => MindfulnessItem::TOPICS,
            'languages' => ['my', 'en'],
            'cover_max_kb' => max(1, (int) config('atutu.mindfulness.cover_max_kb', 5120)),
            'quota' => $this->contributions->quota($request->user()),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rules(), $this->messages());

        $type = (string) $validated['type'];
        $description = trim((string) ($validated['description'] ?? ''));
        $sourceUrl = trim((string) ($validated['source_url'] ?? ''));

        if (in_array($type, self::WRITTEN_TYPES, true) && mb_strlen($description) < 40) {
            $label = match ($type) {
                MindfulnessItem::TYPE_GUIDE => 'guide',
                MindfulnessItem::TYPE_ARTICLE => 'article',
                default => 'practice',
            };

            throw ValidationException::withMessages([
                'description' => ['Write at least a few sentences so a reader can use this '.$label.'.'],
            ]);
        }

        if (in_array($type, self::LINKED_TYPES, true) && $sourceUrl === '') {
            throw ValidationException::withMessages([
                'source_url' => ['Add a link to the '.($type === MindfulnessItem::TYPE_BOOK ? 'book' : 'talk').', since uploads are not accepted here yet.'],
            ]);
        }

        $item = $this->contributions->submit($request->user(), [
            'type' => $type,
            'title' => $validated['title'],
            'title_myanmar' => $validated['title_myanmar'] ?? null,
            'teacher' => $validated['teacher'] ?? null,
            'narrator' => $validated['narrator'] ?? null,
            'description' => $description !== '' ? $description : null,
            'source_url' => $sourceUrl !== '' ? $sourceUrl : null,
            'topic' => $validated['topic'] ?? 'general',
            'language' => $validated['language'] ?? 'my',
            'duration_seconds' => (int) ($validated['duration_seconds'] ?? 0),
            'page_count' => (int) ($validated['page_count'] ?? 0),
        ], $request->file('cover'));

        return response()->json([
            'item' => (new MindfulnessItemResource($item))->resolve($request) + [
                'status' => $item->status,
                'review_note' => $item->review_note,
            ],
            'quota' => $this->contributions->quota($request->user()),
        ], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(MindfulnessItem::STATUSES)],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);
        $page = (int) ($validated['page'] ?? 1);

        $mine = fn () => MindfulnessItem::query()
            ->where('created_by', $request->user()->id)
            ->community();

        $query = $mine()->when(
            isset($validated['status']),
            fn ($query) => $query->where('status', $validated['status']),
        );

        $total = (clone $query)->count();

        $items = $query->latest('id')->forPage($page, $limit)->get();

        return response()->json([
            'data' => $items->map(fn (MindfulnessItem $item) => [
                ...(new MindfulnessItemResource($item))->resolve($request),
                'status' => $item->status,
                'review_note' => $item->review_note,
                'reviewed_at' => optional($item->reviewed_at)->toIso8601String(),
            ])->all(),
            'meta' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'has_more' => $page * $limit < $total,
                'counts' => [
                    'pending' => $mine()->where('status', MindfulnessItem::STATUS_PENDING)->count(),
                    'approved' => $mine()->where('status', MindfulnessItem::STATUS_APPROVED)->count(),
                    'rejected' => $mine()->where('status', MindfulnessItem::STATUS_REJECTED)->count(),
                ],
                'quota' => $this->contributions->quota($request->user()),
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(): array
    {
        return [
            'type' => ['required', Rule::in(MindfulnessItem::TYPES)],
            'title' => ['required', 'string', 'max:180'],
            'title_myanmar' => ['nullable', 'string', 'max:220'],
            'teacher' => ['nullable', 'string', 'max:120'],
            'narrator' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:12000'],
            'source_url' => ['nullable', 'url', 'max:600'],
            'topic' => ['nullable', Rule::in(MindfulnessItem::TOPICS)],
            'language' => ['nullable', Rule::in(['my', 'en'])],
            'duration_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'page_count' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'cover' => [
                'nullable',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:'.max(1, (int) config('atutu.mindfulness.cover_max_kb', 5120)),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function messages(): array
    {
        return [
            'source_url.url' => 'That link does not look like a web address.',
            'cover.image' => 'The cover must be a photo.',
        ];
    }
}
