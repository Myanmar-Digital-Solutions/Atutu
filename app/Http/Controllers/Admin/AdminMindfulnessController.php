<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Mindfulness\Models\MonkQuestion;
use App\Modules\Mindfulness\Models\MindfulnessItem;
use App\Modules\Mindfulness\Models\MeditationSession;
use App\Modules\Mindfulness\Models\PadedSession;
use App\Modules\Mindfulness\Services\MindfulnessContributionService;
use App\Modules\Mindfulness\Support\MindfulnessMedia;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AdminMindfulnessController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $type = (string) $request->query('type', 'all');
        $state = (string) $request->query('state', 'all');

        if ($type !== 'all' && ! in_array($type, MindfulnessItem::TYPES, true)) {
            $type = 'all';
        }

        if (! in_array($state, ['all', 'published', 'draft', 'featured', 'missing', 'awaiting'], true)) {
            $state = 'all';
        }

        $items = MindfulnessItem::query()
            ->when($search !== '', fn (Builder $query) => $query->search($search))
            ->when($type !== 'all', fn (Builder $query) => $query->where('type', $type))
            ->when($state === 'published', fn (Builder $query) => $query->where('is_published', true))
            ->when($state === 'draft', fn (Builder $query) => $query->where('is_published', false))
            ->when($state === 'featured', fn (Builder $query) => $query->where('is_featured', true))
            ->when($state === 'awaiting', fn (Builder $query) => $query->awaitingReview())
            ->when($state === 'missing', fn (Builder $query) => $query->where(function (Builder $query): void {
                $query->whereNull('media_path')->orWhere('media_path', '');
            }))
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        $stats = [
            'total' => MindfulnessItem::query()->count(),
            'published' => MindfulnessItem::query()->where('is_published', true)->count(),
            'draft' => MindfulnessItem::query()->where('is_published', false)->count(),
            'featured' => MindfulnessItem::query()->where('is_featured', true)->count(),
            'media_ready' => MindfulnessItem::query()->whereNotNull('media_path')->where('media_path', '!=', '')->count(),
            'missing_media' => MindfulnessItem::query()->where(fn (Builder $query) => $query->whereNull('media_path')->orWhere('media_path', ''))->count(),
            'sessions' => PadedSession::query()->count(),
            'beads' => (int) PadedSession::query()->sum('bead_count'),
            'practice_minutes' => (int) round(((int) PadedSession::query()->sum('duration_seconds')) / 60),
            'meditation_sessions' => MeditationSession::query()->count(),
            'meditation_minutes' => (int) round(((int) MeditationSession::query()->sum('duration_seconds')) / 60),
            'meditation_streak_today' => MeditationSession::query()->whereDate('started_at', today())->distinct('user_id')->count('user_id'),
            'questions_pending' => MonkQuestion::query()->pending()->count(),
            'contributions_pending' => MindfulnessItem::query()->awaitingReview()->count(),
        ];

        $typeCounts = MindfulnessItem::query()
            ->selectRaw('type, COUNT(*) as aggregate')
            ->groupBy('type')
            ->pluck('aggregate', 'type');

        $recentSessions = PadedSession::query()
            ->with('user:id,name,username')
            ->latest('started_at')
            ->limit(10)
            ->get();

        return view('admin.mindfulness.index', compact(
            'items',
            'stats',
            'typeCounts',
            'recentSessions',
            'search',
            'type',
            'state',
        ));
    }

    public function create(): View
    {
        return view('admin.mindfulness.form', [
            'item' => new MindfulnessItem([
                'type' => MindfulnessItem::TYPE_BOOK,
                'topic' => 'general',
                'language' => 'my',
                'is_published' => true,
            ]),
            'topics' => MindfulnessItem::TOPICS,
        ]);
    }

    public function store(Request $request, AuditLogger $audit, MindfulnessMedia $media): RedirectResponse
    {
        $data = $this->validated($request);
        $files = $this->storeUploads($request, $data['type'], $media);
        $data = [...$data, ...$files];
        $data['slug'] = MindfulnessItem::uniqueSlug($data['title']);
        $data['created_by'] = $request->user()->id;
        $data['published_at'] = $data['is_published'] ? now() : null;

        $item = MindfulnessItem::query()->create($data);

        $audit->log('admin.mindfulness_item_created', $request->user(), $item, [
            'type' => $item->type,
            'title' => $item->title,
        ]);

        return redirect()
            ->route('admin.mindfulness.index')
            ->with('status', 'Mindfulness item "'.$item->title.'" created.');
    }

    public function edit(MindfulnessItem $item): View
    {
        return view('admin.mindfulness.form', [
            'item' => $item,
            'topics' => MindfulnessItem::TOPICS,
        ]);
    }

    public function update(Request $request, MindfulnessItem $item, AuditLogger $audit, MindfulnessMedia $media): RedirectResponse
    {
        $data = $this->validated($request);
        $files = $this->storeUploads($request, $data['type'], $media);
        $data = [...$data, ...$files];

        if ($item->title !== $data['title']) {
            $data['slug'] = MindfulnessItem::uniqueSlug($data['title'], $item->id);
        }

        if ($data['is_published'] && $item->published_at === null) {
            $data['published_at'] = now();
        }

        $previousCover = $item->cover_path;
        $previousMedia = $item->media_path;

        $item->fill($data)->save();

        if (array_key_exists('cover_path', $files) && $previousCover !== $files['cover_path']) {
            $media->delete($previousCover);
        }

        if (array_key_exists('media_path', $files) && $previousMedia !== $files['media_path']) {
            $media->delete($previousMedia);
        }

        $audit->log('admin.mindfulness_item_updated', $request->user(), $item, [
            'type' => $item->type,
            'title' => $item->title,
        ]);

        return redirect()
            ->route('admin.mindfulness.index')
            ->with('status', 'Mindfulness item "'.$item->title.'" updated.');
    }

    public function toggle(Request $request, MindfulnessItem $item, AuditLogger $audit): RedirectResponse
    {
        $item->is_published = ! $item->is_published;
        if ($item->is_published && $item->published_at === null) {
            $item->published_at = now();
        }
        $item->save();

        $audit->log('admin.mindfulness_item_published', $request->user(), $item, [
            'is_published' => $item->is_published,
        ]);

        return back()->with('status', 'Item '.($item->is_published ? 'published' : 'unpublished').'.');
    }

    public function destroy(Request $request, MindfulnessItem $item, AuditLogger $audit, MindfulnessMedia $media): RedirectResponse
    {
        $title = $item->title;
        $id = $item->id;

        $media->delete($item->cover_path);
        $media->delete($item->media_path);
        $item->delete();

        $audit->log('admin.mindfulness_item_deleted', $request->user(), null, [
            'mindfulness_item_id' => $id,
            'title' => $title,
        ]);

        return redirect()
            ->route('admin.mindfulness.index')
            ->with('status', 'Mindfulness item "'.$title.'" deleted.');
    }

    public function questions(Request $request): View
    {
        $state = (string) $request->query('state', 'pending');
        $state = in_array($state, ['all', 'pending', 'answered', 'rejected', 'public'], true) ? $state : 'pending';

        $questions = MonkQuestion::query()
            ->with(['user:id,name,username', 'answerer:id,name'])
            ->when($state === 'pending', fn (Builder $query) => $query->pending())
            ->when($state === 'answered', fn (Builder $query) => $query->answered())
            ->when($state === 'rejected', fn (Builder $query) => $query->where('status', MonkQuestion::STATUS_REJECTED))
            ->when($state === 'public', fn (Builder $query) => $query->public())
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        return view('admin.mindfulness.questions', [
            'questions' => $questions,
            'state' => $state,
            'counts' => [
                'pending' => MonkQuestion::query()->pending()->count(),
                'answered' => MonkQuestion::query()->answered()->count(),
                'rejected' => MonkQuestion::query()->where('status', MonkQuestion::STATUS_REJECTED)->count(),
                'public' => MonkQuestion::query()->public()->count(),
            ],
        ]);
    }

    public function answerQuestion(Request $request, MonkQuestion $question, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'answer' => ['required', 'string', 'min:10', 'max:10000'],
        ]);

        $question->fill([
            'answer' => $validated['answer'],
            'answered_by' => $request->user()->id,
            'answered_at' => now(),
            'status' => MonkQuestion::STATUS_ANSWERED,
        ])->save();

        $audit->log('admin.monk_question_answered', $request->user(), $question, [
            'monk_question_id' => $question->id,
        ]);

        return back()->with('status', 'Answer posted for question #'.$question->id.'.');
    }

    public function toggleQuestion(Request $request, MonkQuestion $question, AuditLogger $audit): RedirectResponse
    {
        $question->is_public = ! $question->is_public;
        $question->save();

        $audit->log('admin.monk_question_visibility', $request->user(), $question, [
            'is_public' => $question->is_public,
        ]);

        return back()->with('status', 'Question #'.$question->id.' '.($question->is_public ? 'published to Popular Q&A' : 'hidden from Popular Q&A').'.');
    }

    public function rejectQuestion(Request $request, MonkQuestion $question, AuditLogger $audit): RedirectResponse
    {
        $question->status = $question->status === MonkQuestion::STATUS_REJECTED
            ? MonkQuestion::STATUS_PENDING
            : MonkQuestion::STATUS_REJECTED;
        $question->save();

        $audit->log('admin.monk_question_status', $request->user(), $question, [
            'status' => $question->status,
        ]);

        return back()->with('status', 'Question #'.$question->id.' marked '.$question->status.'.');
    }

    /**
     * Review queue for the offerings members submit from the Mindfulness mini app.
     */
    public function contributions(Request $request): View
    {
        $state = (string) $request->query('state', 'pending');
        $state = in_array($state, ['all', 'pending', 'approved', 'rejected'], true) ? $state : 'pending';

        $items = MindfulnessItem::query()
            ->community()
            ->with(['contributor:id,name,username,phone', 'reviewer:id,name'])
            ->when($state !== 'all', fn (Builder $query) => $query->where('status', $state))
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        return view('admin.mindfulness.contributions', [
            'items' => $items,
            'state' => $state,
            'counts' => [
                'pending' => MindfulnessItem::query()->community()->where('status', MindfulnessItem::STATUS_PENDING)->count(),
                'approved' => MindfulnessItem::query()->community()->where('status', MindfulnessItem::STATUS_APPROVED)->count(),
                'rejected' => MindfulnessItem::query()->community()->where('status', MindfulnessItem::STATUS_REJECTED)->count(),
                'total' => MindfulnessItem::query()->community()->count(),
            ],
        ]);
    }

    public function approveContribution(
        Request $request,
        MindfulnessItem $item,
        MindfulnessContributionService $contributions,
        AuditLogger $audit,
    ): RedirectResponse {
        $item = $contributions->approve($item, $request->user());

        $audit->log('admin.mindfulness_contribution_approved', $request->user(), $item, [
            'title' => $item->title,
            'contributor_id' => $item->created_by,
        ]);

        return back()->with('status', 'Offering "'.$item->title.'" published.');
    }

    public function rejectContribution(
        Request $request,
        MindfulnessItem $item,
        MindfulnessContributionService $contributions,
        AuditLogger $audit,
    ): RedirectResponse {
        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $item = $contributions->reject($item, $request->user(), $validated['note'] ?? null);

        $audit->log('admin.mindfulness_contribution_rejected', $request->user(), $item, [
            'title' => $item->title,
            'contributor_id' => $item->created_by,
            'note' => $item->review_note,
        ]);

        return back()->with('status', 'Offering "'.$item->title.'" declined.');
    }

    /**
     * A declined offering goes back to the queue without crediting the contributor
     * twice — the service only pays points on approval.
     */
    public function restoreContribution(
        Request $request,
        MindfulnessItem $item,
        MindfulnessContributionService $contributions,
        AuditLogger $audit,
    ): RedirectResponse {
        $item = $contributions->restore($item, $request->user());

        $audit->log('admin.mindfulness_contribution_restored', $request->user(), $item, [
            'title' => $item->title,
        ]);

        return back()->with('status', 'Offering "'.$item->title.'" is pending again.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        $coverMax = max(1, (int) config('atutu.mindfulness.cover_max_kb', 5120));
        $mediaMax = max(1, (int) config('atutu.mindfulness.media_max_kb', 512000));

        $validated = $request->validate([
            'type' => ['required', Rule::in(MindfulnessItem::TYPES)],
            'title' => ['required', 'string', 'max:180'],
            'title_myanmar' => ['nullable', 'string', 'max:220'],
            'teacher' => ['nullable', 'string', 'max:120'],
            'narrator' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:5000'],
            'excerpt' => ['nullable', 'string', 'max:280'],
            'topic' => ['required', Rule::in(MindfulnessItem::TOPICS)],
            'language' => ['required', Rule::in(['my', 'en'])],
            'duration_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'page_count' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'position' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'is_featured' => ['nullable', 'boolean'],
            'is_published' => ['nullable', 'boolean'],
            'cover' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.$coverMax],
            'media' => ['nullable', 'file', 'max:'.$mediaMax],
        ]);

        $type = $validated['type'];
        $mediaFile = $request->file('media');

        if ($mediaFile instanceof UploadedFile) {
            $allowed = match ($type) {
                MindfulnessItem::TYPE_BOOK => ['pdf'],
                MindfulnessItem::TYPE_AUDIO => ['mp3', 'm4a', 'aac', 'wav', 'ogg', 'opus'],
                MindfulnessItem::TYPE_VIDEO => ['mp4', 'webm', 'mov', 'm4v'],
                MindfulnessItem::TYPE_PRACTICE => ['mp3', 'm4a', 'mp4', 'webm'],
                default => [],
            };

            $extension = strtolower($mediaFile->getClientOriginalExtension() ?: (string) $mediaFile->extension());

            if (! in_array($extension, $allowed, true)) {
                throw ValidationException::withMessages([
                    'media' => ['The media file must be one of: '.implode(', ', $allowed).'.'],
                ]);
            }
        }

        return [
            'type' => $validated['type'],
            'title' => $validated['title'],
            'title_myanmar' => $validated['title_myanmar'] ?? null,
            'teacher' => $validated['teacher'] ?? null,
            'narrator' => $validated['narrator'] ?? null,
            'description' => $validated['description'] ?? null,
            'excerpt' => $validated['excerpt'] ?? null,
            'topic' => $validated['topic'],
            'language' => $validated['language'],
            'duration_seconds' => (int) ($validated['duration_seconds'] ?? 0),
            'page_count' => (int) ($validated['page_count'] ?? 0),
            'position' => (int) ($validated['position'] ?? 0),
            'is_featured' => (bool) ($validated['is_featured'] ?? false),
            'is_published' => (bool) ($validated['is_published'] ?? false),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function storeUploads(Request $request, string $type, MindfulnessMedia $media): array
    {
        $data = [];

        if ($request->hasFile('cover')) {
            $data['cover_path'] = $media->storeCover($request->file('cover'));
        }

        if ($request->hasFile('media')) {
            /** @var UploadedFile $file */
            $file = $request->file('media');

            $data['media_path'] = $media->storeMedia($file, $type);
            $data['media_mime'] = $file->getClientMimeType() ?: $file->getMimeType();
            $data['media_size'] = (int) $file->getSize();
        }

        return $data;
    }
}
