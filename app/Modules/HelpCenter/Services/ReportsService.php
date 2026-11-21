<?php

namespace App\Modules\HelpCenter\Services;

use App\Modules\HelpCenter\Models\Article;
use App\Modules\HelpCenter\Models\Category;
use App\Modules\Suite\Models\SuiteWorkspace;
use Illuminate\Support\Collection;

/**
 * What the help centre looks like from above: how much has been written, what
 * is out there being read, and which answers carry the most traffic.
 */
class ReportsService
{
    /**
     * @return array<string, mixed>
     */
    public function overview(SuiteWorkspace $workspace): array
    {
        $articles = Article::query()
            ->where('workspace_id', $workspace->id)
            ->get(['id', 'status', 'views', 'helpful_count', 'not_helpful_count']);

        $byStatus = [];

        foreach (Article::STATUSES as $status) {
            $byStatus[$status] = $articles->where('status', $status)->count();
        }

        $top = Article::query()
            ->where('workspace_id', $workspace->id)
            ->published()
            ->with('category')
            ->orderByDesc('views')
            ->orderBy('id')
            ->limit(5)
            ->get();

        $recent = Article::query()
            ->where('workspace_id', $workspace->id)
            ->with('category')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        return [
            'counts' => [
                'articles' => $articles->count(),
                'categories' => $this->categoryCount($workspace),
                'by_status' => $byStatus,
                'views' => (int) $articles->sum('views'),
                'helpful_votes' => (int) $articles->sum('helpful_count'),
                'not_helpful_votes' => (int) $articles->sum('not_helpful_count'),
            ],
            'top' => $this->brief($top),
            'recent' => $this->brief($recent),
        ];
    }

    /**
     * A slim row for the dashboard: the shelf it sits on and how it is doing.
     *
     * @param  Collection<int, Article>  $rows
     * @return list<array<string, mixed>>
     */
    private function brief(Collection $rows): array
    {
        return $rows->map(static fn (Article $article): array => [
            'id' => (int) $article->id,
            'title' => $article->title,
            'slug' => $article->slug,
            'status' => $article->status,
            'category' => $article->category?->name,
            'views' => (int) $article->views,
            'helpful_count' => (int) $article->helpful_count,
            'not_helpful_count' => (int) $article->not_helpful_count,
        ])->values()->all();
    }

    private function categoryCount(SuiteWorkspace $workspace): int
    {
        return (int) Category::query()
            ->where('workspace_id', $workspace->id)
            ->count();
    }
}
