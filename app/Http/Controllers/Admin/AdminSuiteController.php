<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteSetting;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Services\WorkspaceService;
use App\Modules\Suite\Support\SuiteApps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The operator's view of the Business Suite: who opened a workspace, how many seats
 * they are filling and what each app has been configured to do.
 *
 * This page is deliberately read-only. A seat, a role and an app setting belong to the
 * merchant and are changed from the suite itself, where the workspace admin's own
 * permissions are checked; nothing here reaches past them to edit somebody's books.
 */
class AdminSuiteController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request, WorkspaceService $workspaces): View
    {
        $search = trim((string) $request->query('q', ''));
        $category = (string) $request->query('category', 'all');

        $query = SuiteWorkspace::query()->with('owner')->withCount('members');

        if ($search !== '') {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%';

            $query->where(function (Builder $inner) use ($like): void {
                $inner->where('name', 'like', $like)
                    ->orWhere('slug', 'like', $like)
                    ->orWhereHas('owner', fn (Builder $owner): mixed => $owner->where('name', 'like', $like));
            });
        }

        if (in_array($category, SuiteWorkspace::CATEGORIES, true)) {
            $query->where('category', $category);
        }

        $rows = $query->orderByDesc('id')->paginate(25)->withQueryString();
        $seats = $rows->getCollection()
            ->mapWithKeys(fn (SuiteWorkspace $workspace): array => [(int) $workspace->id => $workspaces->seats($workspace)]);

        return view('admin.suite.index', [
            'workspaces' => $rows,
            'seats' => $seats,
            'search' => $search,
            'category' => $category,
            'stats' => $this->stats($workspaces),
        ]);
    }

    public function show(SuiteWorkspace $workspace, WorkspaceService $workspaces): View
    {
        $workspace->load('owner', 'directory');

        $members = SuiteMember::query()
            ->with('user')
            ->where('workspace_id', $workspace->id)
            ->orderByRaw("case role when 'owner' then 0 when 'admin' then 1 when 'manager' then 2 when 'agent' then 3 else 4 end")
            ->get();

        $settings = SuiteSetting::query()
            ->where('workspace_id', $workspace->id)
            ->get()
            ->keyBy('app');

        return view('admin.suite.show', [
            'workspace' => $workspace,
            'members' => $members,
            'settings' => $settings,
            'seats' => $workspaces->seats($workspace),
            'apps' => SuiteApps::ORDER,
        ]);
    }

    /**
     * @return array<string, int>
     */
    private function stats(WorkspaceService $workspaces): array
    {
        $paid = SuiteWorkspace::query()
            ->get()
            ->filter(fn (SuiteWorkspace $workspace): bool => $workspaces->seats($workspace)['plan'] !== null);

        return [
            'workspaces' => SuiteWorkspace::query()->count(),
            'active' => SuiteWorkspace::query()->where('status', SuiteWorkspace::STATUS_ACTIVE)->count(),
            'seats' => SuiteMember::query()->count(),
            'people' => SuiteMember::query()->distinct()->count('user_id'),
            'paid' => $paid->count(),
            'settings' => SuiteSetting::query()->count(),
        ];
    }
}
