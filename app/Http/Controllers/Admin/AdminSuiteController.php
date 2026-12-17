<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Subscriptions\Models\SuitePlan;
use App\Modules\Subscriptions\Services\SuiteSubscriptionService;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteSetting;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Services\WorkspaceService;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuiteAvailability;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * The operator's view of the Business Suite, and the platform's hand on it: who
 * opened a workspace, how many seats they are filling and what each app has been
 * configured to do, plus the switches that change all three.
 *
 * Every write here goes through the same services the suite uses on its own tenants,
 * so a seat cap, a role ladder and an owner's seat bind the console exactly as they
 * bind the merchant, and each change is audited against the operator who made it.
 * What the platform does hold outright is the licence — a plan is granted or withdrawn
 * here for the pilot, the waived fee and
 * the sale closed offline, where no wallet of the merchant is touched.
 */
class AdminSuiteController extends Controller
{
    use InteractsWithAdminPanel;

    /** How many workspaces the seat picker on a person's page offers at once. */
    private const PICKER_LIMIT = 200;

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

        $rows = $query->orderByDesc('id')->paginate(100)->withQueryString();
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

    public function show(
        SuiteWorkspace $workspace,
        WorkspaceService $workspaces,
        SuiteSubscriptionService $billing,
        SuiteAvailability $availability,
    ): View {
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
            'billing' => $billing->status($workspace),
            'availability' => $availability->forWorkspace($workspace),
            'apps' => SuiteApps::ORDER,
            'roles' => $this->assignableRoles(),
        ]);
    }

    /**
     * The other direction: every workspace one person holds a seat in, and the one
     * they should hold but do not. A merchant who says "she cannot open Books" is
     * answered from here, without hunting through workspaces for her name.
     */
    public function user(Request $request, User $user, WorkspaceService $workspaces): View
    {
        $this->authorizeAdmin($request);

        $seats = SuiteMember::query()
            ->with('workspace')
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->get();

        $find = trim((string) $request->query('find', ''));

        $candidates = SuiteWorkspace::query()
            ->whereNotIn('id', $seats->pluck('workspace_id')->all())
            ->orderBy('name');

        if ($find !== '') {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $find).'%';

            $candidates->where(function (Builder $inner) use ($like): void {
                $inner->where('name', 'like', $like)->orWhere('slug', 'like', $like);
            });
        }

        $waiting = $candidates->count();

        return view('admin.suite.user', [
            'person' => $user,
            'seats' => $seats,
            'seatsByWorkspace' => $seats->mapWithKeys(fn (SuiteMember $seat): array => [
                (int) $seat->workspace_id => $seat->workspace === null ? null : $workspaces->seats($seat->workspace),
            ]),
            'candidates' => $candidates->limit(self::PICKER_LIMIT)->get(),
            'waiting' => $waiting,
            'find' => $find,
            'roles' => $this->assignableRoles(),
        ]);
    }

    /**
     * Put a workspace on a plan without debiting anybody. The invoice is still raised,
     * unpaid, because the commercial record is what the licence is worth.
     */
    public function grantPlan(
        Request $request,
        SuiteWorkspace $workspace,
        SuiteSubscriptionService $billing,
        AuditLogger $audit,
    ): RedirectResponse {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'suite_plan_id' => ['required', 'integer', 'exists:suite_plans,id'],
            'note' => ['nullable', 'string', 'max:180'],
        ]);

        $plan = SuitePlan::query()->findOrFail($validated['suite_plan_id']);

        $subscription = $billing->grant($workspace, $plan, $validated['note'] ?? null);

        $audit->log('admin.suite_plan_granted', $request->user(), $subscription, [
            'workspace_id' => (int) $workspace->id,
            'suite_plan_id' => (int) $plan->id,
        ]);

        return redirect()
            ->route('admin.suite.show', $workspace)
            ->with('status', $plan->name.' is on '.$workspace->name.' until '
                .($subscription->current_period_end?->format('j M Y') ?? 'further notice').'.');
    }

    public function cancelPlan(
        Request $request,
        SuiteWorkspace $workspace,
        SuiteSubscriptionService $billing,
        AuditLogger $audit,
    ): RedirectResponse {
        $this->authorizeAdmin($request);

        $state = $billing->status($workspace, false);

        if (! ($state['licensed'] ?? false)) {
            return redirect()
                ->route('admin.suite.show', $workspace)
                ->with('status', $workspace->name.' is not on a suite plan.');
        }

        $billing->cancel($workspace->owner ?? $request->user(), $workspace);

        $audit->log('admin.suite_plan_cancelled', $request->user(), $workspace, [
            'workspace_id' => (int) $workspace->id,
            'plan' => $state['plan']['name'] ?? null,
        ]);

        return redirect()
            ->route('admin.suite.show', $workspace)
            ->with('status', 'The plan is off '.$workspace->name.'. Its apps are closed while the paywall stands.');
    }

    /**
     * Seat somebody from the console: by the phone number or @username an operator is
     * reading out over the phone, or by account when they came from that person's page.
     *
     * The seat cap is not lifted here. It is the commercial rule the merchant is under,
     * so a full workspace is answered the same way from either side — grant a plan that
     * covers more seats on this page, then seat the person.
     */
    public function storeMember(Request $request, WorkspaceService $workspaces, AuditLogger $audit): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'workspace_id' => ['required', 'integer', 'exists:suite_workspaces,id'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'phone' => ['nullable', 'string', 'max:40'],
            'username' => ['nullable', 'string', 'max:80'],
            'role' => ['required', 'string', 'in:'.implode(',', $this->assignableRoles())],
            'job_title' => ['nullable', 'string', 'max:120'],
        ], [
            'role.required' => 'Choose what this person may do.',
        ]);

        $workspace = SuiteWorkspace::query()->findOrFail((int) $validated['workspace_id']);
        $target = $this->seatTarget($workspaces, $validated);

        $member = $workspaces->platformSeat($workspace, $target, $validated['role'], $validated['job_title'] ?? null);

        $audit->log('admin.suite_seat_added', $request->user(), $member, [
            'workspace_id' => (int) $workspace->id,
            'user_id' => (int) $target->id,
            'role' => $member->role,
        ]);

        return $this->finished($request, $member, ($target->name ?: 'That account').' now holds a '
            .ucfirst($member->role).' seat in '.$workspace->name.'.');
    }

    public function updateMember(Request $request, SuiteMember $member, WorkspaceService $workspaces, AuditLogger $audit): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'role' => ['required', 'string', 'in:'.implode(',', $this->assignableRoles())],
        ]);

        $before = $member->role;

        $member = $workspaces->platformRole($member, $validated['role']);

        $audit->log('admin.suite_seat_role_changed', $request->user(), $member, [
            'workspace_id' => (int) $member->workspace_id,
            'user_id' => (int) $member->user_id,
            'from' => $before,
            'to' => $member->role,
        ]);

        return $this->finished($request, $member, $this->who($member).' is now a '
            .ucfirst($member->role).' in '.$this->workspaceName($member).'.');
    }

    /**
     * Per-app overrides, which is how an accountant becomes a manager in Books without
     * becoming one everywhere. A blank row drops the override, so the seat falls back
     * to its workspace role.
     */
    public function updateMemberApps(Request $request, SuiteMember $member, WorkspaceService $workspaces, AuditLogger $audit): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'app_roles' => ['present', 'array'],
            'app_roles.*' => ['nullable', 'string', 'in:'.implode(',', SuiteMember::ROLES)],
        ]);

        $member = $workspaces->platformAppRoles($member, $validated['app_roles']);

        $audit->log('admin.suite_seat_app_roles_changed', $request->user(), $member, [
            'workspace_id' => (int) $member->workspace_id,
            'user_id' => (int) $member->user_id,
            'app_roles' => $member->app_roles ?? [],
        ]);

        return $this->finished($request, $member, 'Per-app roles saved for '.$this->who($member).'.');
    }

    public function destroyMember(Request $request, SuiteMember $member, WorkspaceService $workspaces, AuditLogger $audit): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $who = $this->who($member);
        $where = $this->workspaceName($member);

        $workspaces->platformUnseat($member);

        $audit->log('admin.suite_seat_removed', $request->user(), $member, [
            'workspace_id' => (int) $member->workspace_id,
            'user_id' => (int) $member->user_id,
        ]);

        return $this->finished($request, $member, $who.' no longer holds a seat in '.$where.'.');
    }

    /**
     * One app's switch for one workspace — the same switch the owner has, held by the
     * platform for the tenant whose owner cannot reach the screen.
     */
    public function toggleApp(
        Request $request,
        SuiteWorkspace $workspace,
        string $app,
        WorkspaceService $workspaces,
        SuiteAvailability $availability,
        AuditLogger $audit,
    ): RedirectResponse {
        $this->authorizeAdmin($request);

        if (! in_array($app, SuiteApps::slugs(), true)) {
            abort(404, 'Unknown suite application ['.$app.'].');
        }

        $validated = $request->validate(['open' => ['required', 'boolean']]);

        $open = (bool) $validated['open'];

        $workspaces->platformAppSwitch($workspace, $app, $open);

        $audit->log('admin.suite_app_toggled', $request->user(), $workspace, [
            'workspace_id' => (int) $workspace->id,
            'app' => $app,
            'open' => $open,
        ]);

        // Switching an app on is not the same as it opening: the licence still decides.
        // Saying which side refused is what stops the operator from clicking twice.
        $state = $availability->state($workspace, $app);

        $advice = $open && ! $state['open']
            ? ', and '.$this->lockAdvice((string) $state['locked_reason']).' still stands between it and the workspace'
            : '';

        return redirect()
            ->route('admin.suite.show', $workspace)
            ->with('status', SuiteApps::name($app).' is '
                .($open ? 'switched on' : 'switched off').' for '.$workspace->name.$advice.'.');
    }

    /**
     * Suspend or reactivate a workspace. This is the lock-out, not a label: both suite
     * gates refuse a suspended tenant, so its members keep their accounts and their
     * data and lose the suite until it is switched back.
     */
    public function updateStatus(Request $request, SuiteWorkspace $workspace, WorkspaceService $workspaces, AuditLogger $audit): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'status' => ['required', 'string', 'in:'.implode(',', SuiteWorkspace::STATUSES)],
            'reason' => ['nullable', 'string', 'max:180'],
        ]);

        $before = $workspace->status;

        $workspace = $workspaces->platformStatus($workspace, $validated['status']);

        $audit->log('admin.suite_workspace_status', $request->user(), $workspace, [
            'workspace_id' => (int) $workspace->id,
            'from' => $before,
            'to' => $workspace->status,
            'reason' => $validated['reason'] ?? null,
        ]);

        return redirect()
            ->route('admin.suite.show', $workspace)
            ->with('status', $workspace->name.' is '
                .($workspace->isSuspended()
                    ? 'suspended: nobody holding a seat here can open the suite.'
                    : 'active again, and its seats open the suite as before.'));
    }

    /**
     * The columns a workspace describes itself with, corrected by the platform when the
     * merchant cannot: the wrong currency on a ledger, the category that picks the wrong
     * starter apps, the fiscal year that opens in the wrong month.
     */
    public function update(Request $request, SuiteWorkspace $workspace, WorkspaceService $workspaces, AuditLogger $audit): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:160'],
            'category' => ['nullable', 'string', 'in:'.implode(',', SuiteWorkspace::CATEGORIES)],
            'industry' => ['nullable', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:1000'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:160'],
            'address' => ['nullable', 'string', 'max:300'],
            'website' => ['nullable', 'string', 'max:255'],
            'tax_registration_number' => ['nullable', 'string', 'max:60'],
            'currency' => ['nullable', 'string', 'in:'.implode(',', array_keys(SuiteWorkspace::CURRENCIES))],
            'timezone' => ['nullable', 'string', 'max:64'],
            'fiscal_month_start' => ['nullable', 'integer', 'between:1,12'],
        ]);

        $workspace = $workspaces->platformDetails($workspace, $validated);

        $audit->log('admin.suite_workspace_updated', $request->user(), $workspace, [
            'workspace_id' => (int) $workspace->id,
            'name' => $workspace->name,
            'category' => $workspace->category,
            'currency' => $workspace->currencyCode(),
            'timezone' => $workspace->timezone,
            'fiscal_month_start' => $workspace->fiscalYearStartMonth(),
        ]);

        return redirect()
            ->route('admin.suite.show', $workspace)
            ->with('status', 'The details of '.$workspace->name.' are saved.');
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function seatTarget(WorkspaceService $workspaces, array $validated): User
    {
        if (! empty($validated['user_id'])) {
            return User::query()->findOrFail((int) $validated['user_id']);
        }

        $phone = trim((string) ($validated['phone'] ?? ''));
        $username = trim((string) ($validated['username'] ?? ''));

        if ($phone === '' && $username === '') {
            throw ValidationException::withMessages(['phone' => ['Give a phone number or an @username to seat.']]);
        }

        $target = $workspaces->findByContact($phone !== '' ? $phone : null, $username !== '' ? $username : null);

        if ($target === null) {
            throw ValidationException::withMessages([
                ($phone !== '' ? 'phone' : 'username') => ['No Atutu account uses that phone number or username.'],
            ]);
        }

        return $target;
    }

    /**
     * Where a seat write lands. A form says which page sent it because the change has
     * to be visible in the flash: the workspace page shows the seat among its team, the
     * person's page shows it among their seats. Anything else is the workspace page.
     */
    private function finished(Request $request, SuiteMember $member, string $status): RedirectResponse
    {
        return ($request->input('from') === 'user'
            ? redirect()->route('admin.suite.user', (int) $member->user_id)
            : redirect()->route('admin.suite.show', (int) $member->workspace_id))
            ->with('status', $status);
    }

    /**
     * Roles the console may hand out. Ownership is never one of them: it moves by the
     * owner's own transfer inside the suite, so a ledger always has somebody who chose
     * to answer for it.
     *
     * @return list<string>
     */
    private function assignableRoles(): array
    {
        return array_values(array_diff(SuiteMember::ROLES, [SuiteMember::ROLE_OWNER]));
    }

    private function lockAdvice(string $reason): string
    {
        return match ($reason) {
            SuiteAvailability::LOCKED_UNSUBSCRIBED => 'a plan behind the workspace',
            SuiteAvailability::LOCKED_PLAN => 'a plan that covers this app',
            default => 'the switch itself',
        };
    }

    private function who(SuiteMember $member): string
    {
        $member->loadMissing('user');

        return $member->user?->name ?: 'Account #'.$member->user_id;
    }

    private function workspaceName(SuiteMember $member): string
    {
        $member->loadMissing('workspace');

        return $member->workspace?->name ?: 'the workspace';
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
