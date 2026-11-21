<?php

namespace App\Modules\HelpCenter\Support;

use App\Modules\HelpCenter\Models\Article;
use App\Modules\HelpCenter\Models\Category;
use App\Modules\Suite\Models\SuiteMember;

/**
 * The JSON shape the help centre hands out.
 *
 * An article shows its shelf and its author; the counts are the readers'
 * verdict. Nothing personal travels beyond the screens that own the draft.
 */
final class HelpCenterPayload
{
    /**
     * @return array<string, mixed>
     */
    public static function category(Category $category): array
    {
        return [
            'id' => (int) $category->id,
            'name' => $category->name,
            'slug' => $category->slug,
            'description' => $category->description,
            'position' => (int) $category->position,
            'is_public' => (bool) $category->is_public,
            'articles_count' => (int) ($category->articles_count ?? 0),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function article(Article $article): array
    {
        return [
            'id' => (int) $article->id,
            'title' => $article->title,
            'slug' => $article->slug,
            'summary' => $article->summary,
            'body' => $article->body,
            'status' => $article->status,
            'category' => $article->category === null ? null : [
                'id' => (int) $article->category->id,
                'name' => $article->category->name,
                'slug' => $article->category->slug,
            ],
            'author' => self::member($article->author),
            'published_at' => $article->published_at?->toIso8601String(),
            'views' => (int) $article->views,
            'helpful_count' => (int) $article->helpful_count,
            'not_helpful_count' => (int) $article->not_helpful_count,
            'updated_at' => $article->updated_at?->toIso8601String(),
        ];
    }

    /**
     * A shelf as a stranger sees it: what is on it, and nothing else.
     *
     * @return array<string, mixed>
     */
    public static function publicCategory(Category $category): array
    {
        return [
            'id' => (int) $category->id,
            'name' => $category->name,
            'slug' => $category->slug,
            'description' => $category->description,
            'articles_count' => (int) ($category->articles_count ?? 0),
        ];
    }

    /**
     * The same answer the team reads, with the team taken out of it: no draft
     * status, no author, no seat numbers. `body` stays behind unless the reader
     * has asked for this one article.
     *
     * @return array<string, mixed>
     */
    public static function publicArticle(Article $article, bool $withBody = false): array
    {
        return [
            'id' => (int) $article->id,
            'title' => $article->title,
            'slug' => $article->slug,
            'summary' => $article->summary,
            'body' => $withBody ? $article->body : null,
            'category' => $article->category === null ? null : [
                'id' => (int) $article->category->id,
                'name' => $article->category->name,
                'slug' => $article->category->slug,
            ],
            'published_at' => $article->published_at?->toIso8601String(),
            'views' => (int) $article->views,
            'helpful_count' => (int) $article->helpful_count,
            'not_helpful_count' => (int) $article->not_helpful_count,
            'updated_at' => $article->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function member(?SuiteMember $member): ?array
    {
        return $member === null ? null : [
            'id' => (int) $member->id,
            'name' => $member->user?->name,
            'role' => $member->role,
        ];
    }
}
