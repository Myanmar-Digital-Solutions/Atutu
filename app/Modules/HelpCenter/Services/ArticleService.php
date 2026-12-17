<?php

namespace App\Modules\HelpCenter\Services;

use App\Modules\HelpCenter\Models\Article;
use App\Modules\HelpCenter\Models\Category;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Services\CustomFieldService;
use App\Modules\Suite\Support\SuiteSubjects;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The life of a written answer: drafted until it is fit to be read, published
 * when the business stands behind it, archived when it no longer tells the
 * truth.
 *
 * Publishing is the line that matters: an article cannot be published empty,
 * and only a published one is read, counted, or voted on.
 */
class ArticleService
{
    /** How many slug candidates one title may try before it is refused. */
    private const SLUG_ATTEMPTS = 25;

    public function __construct(private readonly CustomFieldService $customFields) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function save(SuiteWorkspace $workspace, array $attributes, ?Article $article = null, ?SuiteMember $actor = null): Article
    {
        $title = trim((string) ($attributes['title'] ?? $article?->title ?? ''));

        if (mb_strlen($title) < 3 || mb_strlen($title) > 200) {
            throw ValidationException::withMessages(['title' => ['An article needs a title of 3 to 200 characters.']]);
        }

        $categoryId = $this->category($workspace, $attributes['category_id'] ?? $article?->category_id);

        $fields = [
            'title' => $title,
            'summary' => $this->text($attributes['summary'] ?? $article?->summary, 300),
            'body' => $this->text($attributes['body'] ?? $article?->body, 20000),
            'category_id' => $categoryId,
        ];

        if ($article === null) {
            $fields['workspace_id'] = $workspace->id;
            $fields['status'] = Article::STATUS_DRAFT;
            $fields['author_member_id'] = $actor?->id;

            return $this->createUnique($workspace, $fields, $title);
        }

        $this->customFields->assertAnswered($workspace, SuiteSubjects::ARTICLE, (int) $article->id);

        $article->fill($fields)->save();

        return $article->fresh();
    }

    /**
     * The business stands behind it. An article cannot be published empty — a
     * blank page is not an answer.
     */
    public function publish(Article $article): Article
    {
        if ($article->isPublished()) {
            throw ValidationException::withMessages(['article' => ['That article is already published.']]);
        }

        if (trim((string) $article->body) === '') {
            throw ValidationException::withMessages(['body' => ['Write the answer before publishing the article.']]);
        }

        $article->forceFill([
            'status' => Article::STATUS_PUBLISHED,
            'published_at' => now(),
        ])->save();

        return $article->fresh();
    }

    /**
     * Take it back off the shelf. The draft stays; only the readers lose it.
     */
    public function unpublish(Article $article): Article
    {
        if (! $article->isPublished()) {
            throw ValidationException::withMessages(['article' => ['Only a published article can be taken back.']]);
        }

        $article->forceFill(['status' => Article::STATUS_DRAFT])->save();

        return $article->fresh();
    }

    /**
     * Retire it from the shelves without losing the words.
     */
    public function archive(Article $article): Article
    {
        if ($article->status === Article::STATUS_ARCHIVED) {
            throw ValidationException::withMessages(['article' => ['That article is already archived.']]);
        }

        $article->forceFill(['status' => Article::STATUS_ARCHIVED])->save();

        return $article->fresh();
    }

    /**
     * A reader arrived. Only a published article is read, so only it is counted.
     */
    public function recordView(Article $article): void
    {
        if (! $article->isPublished()) {
            throw ValidationException::withMessages(['article' => ['Only a published article is read.']]);
        }

        $this->count($article->id, 'views');
    }

    /**
     * The reader's verdict on the answer.
     */
    public function feedback(Article $article, mixed $helpful): void
    {
        if (! $article->isPublished()) {
            throw ValidationException::withMessages(['article' => ['Only a published article takes a vote.']]);
        }

        $this->count($article->id, filter_var($helpful, FILTER_VALIDATE_BOOLEAN) ? 'helpful_count' : 'not_helpful_count');
    }

    /**
     * Counted in SQL, not read into PHP and written back: two readers who arrive
     * in the same second would otherwise each write their own total and one vote
     * would vanish. Counting is also not an edit, so `updated_at` stays put.
     */
    private function count(int $articleId, string $column): void
    {
        DB::connection('business')->table('help_articles')->where('id', $articleId)->increment($column);
    }

    private function category(SuiteWorkspace $workspace, mixed $id): int
    {
        $id = (int) $id;

        $category = $id > 0
            ? Category::query()->where('workspace_id', $workspace->id)->whereKey($id)->first()
            : null;

        if ($category === null) {
            throw ValidationException::withMessages(['category_id' => ['An article sits on a category of this workspace.']]);
        }

        return (int) $category->id;
    }

    /**
     * Save under a slug nobody else holds.
     *
     * Checking and then writing is not atomic, so the unique index is the real
     * arbiter: if two writers pick the same free slug in the same instant, the
     * loser takes the next one up instead of surfacing a database error to a
     * seller who was only trying to publish an answer.
     */
    private function createUnique(SuiteWorkspace $workspace, array $fields, string $title): Article
    {
        for ($attempt = 1; $attempt <= self::SLUG_ATTEMPTS; $attempt++) {
            $fields['slug'] = $this->slug($workspace, $title, $attempt);

            try {
                return Article::query()->create($fields)->fresh();
            } catch (Throwable $exception) {
                if (! $this->isSlugClash($exception)) {
                    throw $exception;
                }
            }
        }

        throw ValidationException::withMessages([
            'title' => ['Too many articles already share that title. Give this one a different name.'],
        ]);
    }

    private function isSlugClash(Throwable $exception): bool
    {
        $message = (string) $exception->getMessage();

        // Both engines name the offending column, so this only ever retries the
        // slug index; a clash on any other constraint still fails loudly.
        return str_contains($message, 'slug')
            && (str_contains($message, 'SQLSTATE[23000]')
                || str_contains($message, 'Duplicate entry')
                || str_contains($message, 'UNIQUE constraint failed'));
    }

    private function slug(SuiteWorkspace $workspace, string $title, int $offset = 1): string
    {
        $base = Str::slug($title);

        if ($base === '') {
            $base = 'article';
        }

        $base = Str::limit($base, 230, '');
        $attempt = max(1, $offset);
        $slug = $attempt > 1 ? $base.'-'.$attempt : $base;

        while (Article::query()->where('workspace_id', $workspace->id)->where('slug', $slug)->exists()) {
            $attempt++;
            $slug = $base.'-'.$attempt;
        }

        return $slug;
    }

    private function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
