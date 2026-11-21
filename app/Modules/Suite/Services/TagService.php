<?php

namespace App\Modules\Suite\Services;

use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Models\Tag;
use App\Modules\Suite\Models\Tagging;
use App\Modules\Suite\Support\SuiteSubjects;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Tags: the vocabulary a shop uses that no schema predicted.
 *
 * A tag is per workspace and optionally per app, so `vip` can mean one thing to
 * Desk and another to Books without either being wrong. Attaching one is
 * idempotent — a person tapping the same label twice does not get two rows, and
 * the second tap is not an error either.
 */
class TagService
{
    public const MAX_PER_SUBJECT = 15;

    public const MAX_TAGS = 300;

    /**
     * Find the tag under this name, creating it the first time it is used.
     */
    public function ensure(SuiteWorkspace $workspace, string $name, ?string $app = null): Tag
    {
        $name = trim($name);

        if (mb_strlen($name) < 1 || mb_strlen($name) > 60) {
            throw ValidationException::withMessages(['name' => ['A tag is between 1 and 60 characters.']]);
        }

        $slug = Tag::slugFor($name);

        if ($slug === '') {
            throw ValidationException::withMessages(['name' => ['A tag needs letters or numbers in it.']]);
        }

        $existing = Tag::query()
            ->where('workspace_id', $workspace->id)
            ->where('slug', $slug)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        if (Tag::query()->where('workspace_id', $workspace->id)->count() >= self::MAX_TAGS) {
            throw ValidationException::withMessages([
                'name' => [sprintf('This workspace has %d tags. Retire one before adding another.', self::MAX_TAGS)],
            ]);
        }

        return Tag::query()->create([
            'workspace_id' => $workspace->id,
            'app' => $app,
            'name' => $name,
            'slug' => $slug,
        ]);
    }

    public function attach(
        SuiteWorkspace $workspace,
        string $token,
        int $subjectId,
        string $name,
        SuiteMember $actor,
    ): Tag {
        $subject = SuiteSubjects::found($workspace, $token, $subjectId);
        $tag = $this->ensure($workspace, $name, SuiteSubjects::app($token));

        $held = Tagging::query()
            ->where('workspace_id', $workspace->id)
            ->where('subject_type', $token)
            ->where('subject_id', $subject->id)
            ->count();

        if ($held >= self::MAX_PER_SUBJECT && ! $this->isTagged($tag, $token, (int) $subject->id)) {
            throw ValidationException::withMessages([
                'name' => [sprintf('A %s wears %d tags at most.', strtolower(SuiteSubjects::label($token)), self::MAX_PER_SUBJECT)],
            ]);
        }

        Tagging::query()->firstOrCreate([
            'workspace_id' => $workspace->id,
            'tag_id' => $tag->id,
            'subject_type' => $token,
            'subject_id' => $subject->id,
        ], ['tagged_by_member_id' => $actor->id]);

        return $tag;
    }

    public function detach(SuiteWorkspace $workspace, string $token, int $subjectId, int $tagId): bool
    {
        return Tagging::query()
            ->where('workspace_id', $workspace->id)
            ->where('tag_id', $tagId)
            ->where('subject_type', $token)
            ->where('subject_id', $subjectId)
            ->delete() > 0;
    }

    /**
     * @return Collection<int, Tag>
     */
    public function forSubject(SuiteWorkspace $workspace, string $token, int $subjectId): Collection
    {
        return Tag::query()
            ->where('suite_tags.workspace_id', $workspace->id)
            ->whereHas('taggings', fn ($query) => $query
                ->where('workspace_id', $workspace->id)
                ->where('subject_type', $token)
                ->where('subject_id', $subjectId))
            ->orderBy('name')
            ->get();
    }

    /**
     * @return Collection<int, Tag>
     */
    public function catalogue(SuiteWorkspace $workspace, ?string $app = null, ?string $term = null): Collection
    {
        return Tag::query()
            ->withCount('taggings')
            ->where('workspace_id', $workspace->id)
            ->when($app !== null, fn ($query) => $query->where('app', $app))
            ->when($term !== null && $term !== '', fn ($query) => $query->where('name', 'like', '%'.addcslashes($term, '%_').'%'))
            ->orderBy('name')
            ->get();
    }

    public function rename(SuiteWorkspace $workspace, Tag $tag, string $name): Tag
    {
        $name = trim($name);

        if (mb_strlen($name) < 1 || mb_strlen($name) > 60) {
            throw ValidationException::withMessages(['name' => ['A tag is between 1 and 60 characters.']]);
        }

        $slug = Tag::slugFor($name);
        $clash = Tag::query()
            ->where('workspace_id', $workspace->id)
            ->where('slug', $slug)
            ->whereKeyNot($tag->id)
            ->exists();

        if ($clash) {
            throw ValidationException::withMessages(['name' => ['This workspace already has a tag by that name.']]);
        }

        $tag->forceFill(['name' => $name, 'slug' => $slug])->save();

        return $tag->fresh();
    }

    public function retire(SuiteWorkspace $workspace, Tag $tag): void
    {
        Tagging::query()
            ->where('workspace_id', $workspace->id)
            ->where('tag_id', $tag->id)
            ->delete();

        $tag->delete();
    }

    private function isTagged(Tag $tag, string $token, int $subjectId): bool
    {
        return Tagging::query()
            ->where('tag_id', $tag->id)
            ->where('subject_type', $token)
            ->where('subject_id', $subjectId)
            ->exists();
    }
}
