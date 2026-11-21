<?php

namespace App\Modules\HelpCenter\Http\Controllers;

use App\Modules\HelpCenter\Models\Article;
use App\Modules\HelpCenter\Services\ArticleService;
use App\Modules\HelpCenter\Support\HelpCenterPayload;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The written answers: drafted until fit to be read, published when the
 * business stands behind them, archived when they no longer tell the truth.
 */
class ArticleController extends HelpCenterController
{
    public function __construct(private readonly ArticleService $articles) {}

    public function index(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $validated = $request->validate([
            'status' => ['nullable', 'string', 'in:'.implode(',', Article::STATUSES)],
            'category_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:80'],
        ]);

        $like = $this->like($validated['q'] ?? null);

        $rows = Article::query()
            ->with('category', 'author.user')
            ->where('workspace_id', $workspace->id)
            ->when(
                ($validated['status'] ?? null) !== null,
                fn ($query) => $query->where('status', $validated['status']),
            )
            ->when(
                ($validated['category_id'] ?? null) !== null,
                fn ($query) => $query->where('category_id', (int) $validated['category_id']),
            )
            ->when($like !== null, function ($query) use ($like) {
                $query->where(static fn ($q) => $q
                    ->where('title', 'like', $like)
                    ->orWhere('summary', 'like', $like)
                    ->orWhere('body', 'like', $like));
            })
            ->orderByRaw('case when status = ? then 0 when status = ? then 1 else 2 end, updated_at desc', [
                Article::STATUS_PUBLISHED,
                Article::STATUS_DRAFT,
            ])
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return response()->json($this->page(
            $rows,
            static fn (Article $article): array => HelpCenterPayload::article($article),
        ));
    }

    public function store(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context);
        $article = $this->articles->save($workspace, $this->rules($request, true), null, $context->member());

        return response()->json(['article' => HelpCenterPayload::article($article->load('category', 'author.user'))], 201);
    }

    public function show(SuiteContext $context, int $article): JsonResponse
    {
        $this->authorize($context, SuiteAccess::ACTION_READ);
        $row = $this->find($context, Article::class, $article, 'No such article in this workspace.');

        return response()->json(['article' => HelpCenterPayload::article($row->load('category', 'author.user'))]);
    }

    public function update(Request $request, SuiteContext $context, int $article): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, Article::class, $article, 'No such article in this workspace.');
        $updated = $this->articles->save($workspace, $this->rules($request, false), $row, $context->member());

        return response()->json(['article' => HelpCenterPayload::article($updated->load('category', 'author.user'))]);
    }

    public function destroy(SuiteContext $context, int $article): JsonResponse
    {
        $this->authorize($context);
        $row = $this->find($context, Article::class, $article, 'No such article in this workspace.');

        $row->delete();

        return response()->json(['removed' => true]);
    }

    public function publish(SuiteContext $context, int $article): JsonResponse
    {
        $this->authorize($context);
        $row = $this->find($context, Article::class, $article, 'No such article in this workspace.');

        return response()->json(['article' => HelpCenterPayload::article($this->articles->publish($row)->load('category', 'author.user'))]);
    }

    public function unpublish(SuiteContext $context, int $article): JsonResponse
    {
        $this->authorize($context);
        $row = $this->find($context, Article::class, $article, 'No such article in this workspace.');

        return response()->json(['article' => HelpCenterPayload::article($this->articles->unpublish($row)->load('category', 'author.user'))]);
    }

    public function archive(SuiteContext $context, int $article): JsonResponse
    {
        $this->authorize($context);
        $row = $this->find($context, Article::class, $article, 'No such article in this workspace.');

        return response()->json(['article' => HelpCenterPayload::article($this->articles->archive($row)->load('category', 'author.user'))]);
    }

    public function view(SuiteContext $context, int $article): JsonResponse
    {
        $this->authorize($context);
        $row = $this->find($context, Article::class, $article, 'No such article in this workspace.');

        $this->articles->recordView($row);

        return response()->json(['views' => (int) $row->fresh()->views]);
    }

    public function feedback(Request $request, SuiteContext $context, int $article): JsonResponse
    {
        $this->authorize($context);
        $row = $this->find($context, Article::class, $article, 'No such article in this workspace.');

        $validated = $request->validate(['helpful' => ['required', 'boolean']]);

        $this->articles->feedback($row, $validated['helpful']);

        $fresh = $row->fresh();

        return response()->json([
            'helpful_count' => (int) $fresh->helpful_count,
            'not_helpful_count' => (int) $fresh->not_helpful_count,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(Request $request, bool $create): array
    {
        $presence = $create ? 'required' : 'sometimes';

        return $request->validate([
            'title' => [$presence, 'string', 'min:3', 'max:200'],
            'summary' => ['nullable', 'string', 'max:300'],
            'body' => ['nullable', 'string', 'max:20000'],
            'category_id' => [$presence, 'integer'],
        ]);
    }
}
