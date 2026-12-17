<?php

namespace App\Modules\HelpCenter\Services;

use App\Modules\HelpCenter\Models\Article;
use App\Modules\HelpCenter\Models\Category;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The shelves the answers live on.
 *
 * A workspace gets one shelf the moment the help centre is used, because an
 * article must sit on a category. Renaming, reordering, a private shelf for
 * team-only answers — that belongs to the merchant.
 */
class CategoryService
{
    /**
     * The workspace's first shelf, created the first time anything needs one.
     */
    public function ensure(SuiteWorkspace $workspace): Category
    {
        $existing = Category::query()
            ->where('workspace_id', $workspace->id)
            ->orderBy('position')
            ->orderBy('id')
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return $this->createUnique($workspace, [
            'workspace_id' => $workspace->id,
            'name' => 'Getting started',
            'description' => 'The first answers a new customer looks for.',
            'position' => 1,
        ], 'category');
    }

    /**
     * @return Collection<int, Category>
     */
    public function all(SuiteWorkspace $workspace): Collection
    {
        $this->ensure($workspace);

        return Category::query()
            ->withCount('articles')
            ->where('workspace_id', $workspace->id)
            ->orderBy('position')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function add(SuiteWorkspace $workspace, array $attributes): Category
    {
        $name = trim((string) ($attributes['name'] ?? ''));

        if ($name === '' || mb_strlen($name) > 80) {
            throw ValidationException::withMessages(['name' => ['Give the category a name of up to 80 characters.']]);
        }

        if (Category::query()->where('workspace_id', $workspace->id)->where('name', $name)->exists()) {
            throw ValidationException::withMessages(['name' => ['A category called '.$name.' already exists.']]);
        }

        $next = (int) Category::query()
            ->where('workspace_id', $workspace->id)
            ->max('position');

        return $this->createUnique($workspace, [
            'workspace_id' => $workspace->id,
            'name' => $name,
            'description' => $this->text($attributes['description'] ?? null, 300),
            'is_public' => (bool) ($attributes['is_public'] ?? true),
            'position' => $next + 1,
        ], 'category');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(SuiteWorkspace $workspace, Category $category, array $attributes): Category
    {
        if (array_key_exists('name', $attributes)) {
            $name = trim((string) $attributes['name']);

            $clash = Category::query()
                ->where('workspace_id', $workspace->id)
                ->where('name', $name)
                ->whereKeyNot($category->id)
                ->exists();

            if ($name === '' || mb_strlen($name) > 80 || $clash) {
                throw ValidationException::withMessages(['name' => ['Another category already uses that name.']]);
            }

            $category->name = $name;
        }

        if (array_key_exists('description', $attributes)) {
            $category->description = $this->text($attributes['description'], 300);
        }

        if (array_key_exists('is_public', $attributes)) {
            $category->is_public = (bool) $attributes['is_public'];
        }

        $category->save();

        return $category->fresh();
    }

    /**
     * Retire a shelf. Articles keep their words, so a category goes only while
     * nothing is sitting on it.
     */
    public function remove(Category $category): void
    {
        if (Article::query()->where('category_id', $category->id)->exists()) {
            throw ValidationException::withMessages([
                'category' => ['This category still has articles. Move them first, then remove it.'],
            ]);
        }

        $category->delete();
    }

    /**
     * Put the shelves in the order a reader would look for them.
     *
     * @param  list<int>  $categoryIds
     */
    public function reorder(SuiteWorkspace $workspace, array $categoryIds): Collection
    {
        $categories = Category::query()
            ->where('workspace_id', $workspace->id)
            ->get()
            ->keyBy('id');

        $ids = array_map(static fn ($id): int => (int) $id, array_values($categoryIds));

        if (count($ids) !== $categories->count() || $categories->keys()->diff($ids)->isNotEmpty()) {
            throw ValidationException::withMessages([
                'categories' => ['List every category of this workspace, once each, in the order you want.'],
            ]);
        }

        BusinessSchema::transaction(function () use ($ids): void {
            foreach (array_values($ids) as $index => $id) {
                Category::query()->whereKey($id)->update(['position' => $index + 1]);
            }
        });

        return $this->all($workspace);
    }

    private function slug(SuiteWorkspace $workspace, string $name, string $fallback, int $offset = 1): string
    {
        $base = Str::slug($name);

        if ($base === '') {
            $base = $fallback;
        }

        $base = Str::limit($base, 90, '');
        $attempt = max(1, $offset);
        $slug = $attempt > 1 ? $base.'-'.$attempt : $base;

        while (Category::query()->where('workspace_id', $workspace->id)->where('slug', $slug)->exists()) {
            $attempt++;
            $slug = $base.'-'.$attempt;
        }

        return $slug;
    }

    /**
     * Write a category under a slug nobody else holds, moving to the next one if
     * the unique index says it was claimed between the check and the write.
     *
     * @param  array<string, mixed>  $fields
     */
    private function createUnique(SuiteWorkspace $workspace, array $fields, string $fallback, int $attemptLimit = 25): Category
    {
        for ($attempt = 1; $attempt <= $attemptLimit; $attempt++) {
            $fields['slug'] = $this->slug($workspace, $fields['name'], $fallback, $attempt);

            try {
                return Category::query()->create($fields);
            } catch (Throwable $exception) {
                if (! $this->isSlugClash($exception)) {
                    throw $exception;
                }
            }
        }

        throw ValidationException::withMessages([
            'name' => ['Too many categories already share that name. Give this one a different name.'],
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

    private function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
