<?php

namespace App\Modules\Suite\Services;

use App\Modules\Suite\Models\SavedView;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\FilterGrammar;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuiteSubjects;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Saved views: a list a person arranged once.
 *
 * A view stores filters and a sort, and the rows are read live every time it is
 * opened. That is why it can be shared with the whole workspace without turning
 * into a screenshot of last Tuesday.
 */
class SavedViewService
{
    public const MAX_PER_SUBJECT = 20;

    public const SORTABLE_DIRECTIONS = ['asc', 'desc'];

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function save(SuiteWorkspace $workspace, SuiteMember $actor, array $attributes, ?SavedView $view = null): SavedView
    {
        $token = (string) ($attributes['subject_type'] ?? $view?->subject_type ?? '');

        if (! SuiteSubjects::has($token)) {
            throw ValidationException::withMessages(['subject_type' => ['That kind of record has no list to save.']]);
        }

        $name = trim((string) ($attributes['name'] ?? $view?->name ?? ''));

        if (mb_strlen($name) < 2 || mb_strlen($name) > 80) {
            throw ValidationException::withMessages(['name' => ['A view needs a name of 2 to 80 characters.']]);
        }

        $clash = SavedView::query()
            ->where('workspace_id', $workspace->id)
            ->where('subject_type', $token)
            ->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->when($view !== null, fn ($query) => $query->whereKeyNot($view->id))
            ->exists();

        if ($clash) {
            throw ValidationException::withMessages(['name' => ['This workspace already keeps a view by that name.']]);
        }

        if ($view === null && SavedView::query()->where('workspace_id', $workspace->id)->where('subject_type', $token)->count() >= self::MAX_PER_SUBJECT) {
            throw ValidationException::withMessages([
                'name' => [sprintf('A %s list holds %d saved views.', strtolower(SuiteSubjects::label($token)), self::MAX_PER_SUBJECT)],
            ]);
        }

        $conditions = FilterGrammar::compile($workspace, $token, (array) ($attributes['filters'] ?? $view?->filters ?? []), 12);

        $sort = trim((string) ($attributes['sort_by'] ?? $view?->sort_by ?? ''));

        if ($sort !== '' && ! in_array($sort, SuiteSubjects::columns($token), true)) {
            throw ValidationException::withMessages(['sort_by' => ['There is no column to sort that list by.']]);
        }

        $dir = strtolower((string) ($attributes['sort_dir'] ?? $view?->sort_dir ?? 'desc'));

        if (! in_array($dir, self::SORTABLE_DIRECTIONS, true)) {
            throw ValidationException::withMessages(['sort_dir' => ['A list sorts up or down.']]);
        }

        $app = (string) ($attributes['app'] ?? $view?->app ?? SuiteSubjects::app($token));

        if (! SuiteApps::has($app)) {
            throw ValidationException::withMessages(['app' => ['That is not a suite app.']]);
        }

        $fields = [
            'app' => $app,
            'subject_type' => $token,
            'name' => $name,
            'filters' => $conditions,
            'sort_by' => $sort === '' ? null : $sort,
            'sort_dir' => $dir,
            'is_shared' => (bool) ($attributes['is_shared'] ?? $view?->is_shared ?? false),
        ];

        if ($view === null) {
            $fields['workspace_id'] = $workspace->id;
            $fields['owner_member_id'] = $actor->id;

            return SavedView::query()->create($fields);
        }

        // Only the owner or a manager may reshape a view the workspace reads.
        $view->fill($fields)->save();

        return $view->fresh();
    }

    /**
     * @return Collection<int, SavedView>
     */
    public function forMember(SuiteWorkspace $workspace, string $token, SuiteMember $member): Collection
    {
        return SavedView::query()
            ->where('workspace_id', $workspace->id)
            ->where('subject_type', $token)
            ->where(fn ($query) => $query
                ->where('is_shared', true)
                ->orWhere('owner_member_id', $member->id))
            ->orderBy('is_shared', 'desc')
            ->orderBy('name')
            ->get();
    }

    public function visible(SuiteWorkspace $workspace, int $id, SuiteMember $member): SavedView
    {
        $view = SavedView::query()
            ->where('workspace_id', $workspace->id)
            ->whereKey($id)
            ->first();

        abort_if($view === null, 404, 'No such saved view in this workspace.');
        abort_unless($view->visibleTo($member), 403, 'That view belongs to somebody else.');

        return $view;
    }

    /**
     * The `?view=` a list page was handed. A view arranged for one kind of
     * record cannot filter another, because its columns belong to a different
     * table — so asking for that is a mistake, not a narrower list.
     */
    public function requested(SuiteWorkspace $workspace, SuiteMember $member, string $token, mixed $id): ?SavedView
    {
        if ((int) $id <= 0) {
            return null;
        }

        $view = $this->visible($workspace, (int) $id, $member);

        abort_if((string) $view->subject_type !== $token, 422, 'That list was saved for a different kind of record.');

        return $view;
    }

    /**
     * Hand an app's own query the view's filters and sort. The caller has
     * already scoped the builder to the workspace and to the subject, so a view
     * can only narrow what its owner could already read — never widen it.
     *
     * @param  Builder  $query
     * @return Builder
     */
    public function apply($query, ?SavedView $view)
    {
        return $this->sort($this->filter($query, $view), $view);
    }

    /**
     * Only the view's conditions. A list that also totals itself on the same
     * builder uses this, because a sort cannot ride on an aggregate query.
     *
     * @param  Builder  $query
     * @return Builder
     */
    public function filter($query, ?SavedView $view)
    {
        if ($view !== null) {
            $token = (string) $view->subject_type;
            $workspace = $view->workspace;
            $conditions = FilterGrammar::read($workspace, $token, (array) $view->filters);

            FilterGrammar::apply($workspace, $token, $query, $conditions);
        }

        return $query;
    }

    /**
     * Only the view's sort — and it has to be the first key the query orders by,
     * which is why the app's own ordering is appended after this call.
     *
     * @param  Builder  $query
     * @return Builder
     */
    public function sort($query, ?SavedView $view)
    {
        if ($view !== null && $view->sort_by !== null && $view->sort_by !== '') {
            $query->orderBy($view->sort_by, $view->sort_dir === 'asc' ? 'asc' : 'desc');
        }

        return $query;
    }

    public function remove(SuiteWorkspace $workspace, SavedView $view): void
    {
        $view->delete();
    }
}
