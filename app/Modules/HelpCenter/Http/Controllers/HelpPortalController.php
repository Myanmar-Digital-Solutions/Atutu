<?php

namespace App\Modules\HelpCenter\Http\Controllers;

use App\Modules\HelpCenter\Models\Article;
use App\Modules\HelpCenter\Models\Category;
use App\Modules\HelpCenter\Services\ArticleService;
use App\Modules\HelpCenter\Support\HelpCenterPayload;
use App\Modules\Suite\Support\SuitePortal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The reading room a business opens to people who hold no seat.
 *
 * Only two things make an answer visible here: the writer published it, and the
 * shelf it sits on is public. A private shelf stays invisible even to someone
 * who guesses an article id, because every query below starts from the published
 * set rather than filtering it afterwards.
 */
class HelpPortalController extends HelpCenterController
{
    public function __construct(private readonly ArticleService $articles) {}

    public function categories(Request $request): JsonResponse
    {
        $workspace = SuitePortal::workspace($request);

        $rows = Category::query()
            ->withCount(['articles' => fn ($query) => $query->where('status', Article::STATUS_PUBLISHED)])
            ->where('workspace_id', $workspace->id)
            ->where('is_public', true)
            ->orderBy('position')
            ->orderBy('name')
            ->get();

        return response()->json([
            'categories' => $rows
                ->map(static fn (Category $category): array => HelpCenterPayload::publicCategory($category))
                ->values()
                ->all(),
        ]);
    }

    public function articles(Request $request): JsonResponse
    {
        $workspace = SuitePortal::workspace($request);

        $validated = $request->validate([
            'category' => ['nullable', 'integer', 'min:1'],
            'q' => ['nullable', 'string', 'max:80'],
        ]);

        $like = $this->like($validated['q'] ?? null);

        $rows = $this->readable($workspace->id)
            ->when(
                ($validated['category'] ?? null) !== null,
                fn ($query) => $query->where('category_id', (int) $validated['category']),
            )
            ->when($like !== null, static function ($query) use ($like): void {
                $query->where(static fn ($q) => $q
                    ->where('title', 'like', $like)
                    ->orWhere('summary', 'like', $like)
                    ->orWhere('body', 'like', $like));
            })
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return response()->json($this->page(
            $rows,
            static fn (Article $article): array => HelpCenterPayload::publicArticle($article),
        ));
    }

    /**
     * One answer, by the slug a shop shares or the id its own screens use.
     *
     * The `{workspace}` segment belongs to the door, not to this method, so the
     * handle is read off the route rather than taken from a positional argument.
     */
    public function article(Request $request): JsonResponse
    {
        $workspace = SuitePortal::workspace($request);

        $row = $this->found($workspace->id, (string) $request->route('article'));

        $this->articles->recordView($row);

        return response()->json(['article' => HelpCenterPayload::publicArticle($row->fresh(), true)]);
    }

    public function feedback(Request $request): JsonResponse
    {
        $workspace = SuitePortal::workspace($request);

        $validated = $request->validate([
            'helpful' => ['required', 'boolean'],
        ]);

        $row = $this->readable($workspace->id)->whereKey((int) $request->route('article'))->first();

        abort_if($row === null, 404, 'No such answer here.');

        $this->articles->feedback($row, $validated['helpful']);

        $fresh = $row->fresh();

        return response()->json([
            'helpful_count' => (int) $fresh->helpful_count,
            'not_helpful_count' => (int) $fresh->not_helpful_count,
        ]);
    }

    private function found(int $workspaceId, string $article): Article
    {
        $row = $this->readable($workspaceId)
            ->when(
                ctype_digit($article),
                fn ($query) => $query->whereKey((int) $article),
                fn ($query) => $query->where('slug', $article),
            )
            ->first();

        abort_if($row === null, 404, 'No such answer here.');

        return $row;
    }

    /**
     * The published answers that sit on a public shelf.
     */
    private function readable(int $workspaceId): Builder
    {
        return Article::query()
            ->with('category')
            ->where('workspace_id', $workspaceId)
            ->where('status', Article::STATUS_PUBLISHED)
            ->whereHas('category', fn ($query) => $query->where('is_public', true));
    }
}
