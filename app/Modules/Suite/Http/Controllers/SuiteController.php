<?php

namespace App\Modules\Suite\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Services\WorkspaceService;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuiteContext;
use App\Modules\Suite\Support\SuiteSettings;
use App\Modules\Suite\Support\SuiteWebEntry;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The Business Suite front door: pick a workspace, see the apps it unlocks and
 * staff it.
 */
class SuiteController extends Controller
{
    public function index(Request $request, WorkspaceService $workspaces): JsonResponse
    {
        return response()->json($workspaces->summary(
            $request->user(),
            $this->requestedWorkspace($request),
        ));
    }

    /**
     * The suite catalogue without needing a workspace seat: the same seven
     * shelves and tiles `GET /suite` carries, and the authoritative list of
     * which apps are built before any workspace exists.
     */
    public function apps(): JsonResponse
    {
        return response()->json(WorkspaceService::cataloguePayload());
    }

    public function workspaces(Request $request, WorkspaceService $workspaces): JsonResponse
    {
        return response()->json([
            'data' => $workspaces->workspaces($request->user())
                ->map(fn (SuiteWorkspace $workspace): array => [
                    'id' => (int) $workspace->id,
                    'name' => $workspace->name,
                    'slug' => $workspace->slug,
                    'category' => $workspace->category,
                    'currency' => $workspace->currencyCode(),
                    'status' => $workspace->status,
                    'business_id' => $workspace->business_id === null ? null : (int) $workspace->business_id,
                ])
                ->values()
                ->all(),
        ]);
    }

    public function storeWorkspace(Request $request, WorkspaceService $workspaces): JsonResponse
    {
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
            'apps' => ['sometimes', 'array', 'min:1'],
            'apps.*' => ['string', 'in:'.implode(',', SuiteApps::slugs())],
        ], [
            'apps.min' => 'Choose at least one app — a workspace with nothing open cannot be used.',
            'apps.*.in' => 'That app is not part of the Business Suite yet.',
        ]);

        $workspace = $workspaces->create($request->user(), $validated);

        return response()->json([
            'workspace' => $this->workspacePayload($workspace, $workspaces),
        ], 201);
    }

    /**
     * Cut the ticket that opens the browser suite for this same account.
     *
     * The desk asking already knows who the person is by token; this passes that
     * identity to a session, so a member who signed in by OTP or a device code
     * reaches their launcher instead of a password door. The workspace is the one
     * the desk is showing, and only when this caller really holds a seat in it.
     */
    public function webEntry(
        Request $request,
        WorkspaceService $workspaces,
        SuiteWebEntry $entries,
    ): JsonResponse {
        $validated = $request->validate([
            'workspace' => ['nullable', 'integer', 'min:1'],
        ]);

        $user = $request->user();
        $workspaceId = isset($validated['workspace']) ? (int) $validated['workspace'] : null;

        if ($workspaceId !== null) {
            abort_if(
                $workspaces->resolve($user, $workspaceId) === null,
                403,
                'You do not hold a seat in that workspace.',
            );
        }

        $ticket = $entries->issue($user, $workspaceId);

        return response()->json([
            'url' => route('suite.entry', ['ticket' => $ticket]),
            'expires_in' => SuiteWebEntry::TTL_SECONDS,
        ]);
    }

    public function updateWorkspace(
        Request $request,
        SuiteContext $context,
        WorkspaceService $workspaces,
    ): JsonResponse {
        abort_unless(
            $context->member()->atLeast(SuiteMember::ROLE_ADMIN),
            403,
            'Only a workspace admin or the owner can change the workspace profile.',
        );

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'min:2', 'max:160'],
            'category' => ['sometimes', 'string', 'in:'.implode(',', SuiteWorkspace::CATEGORIES)],
            'industry' => ['nullable', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:1000'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:160'],
            'address' => ['nullable', 'string', 'max:300'],
            'website' => ['nullable', 'string', 'max:255'],
            'tax_registration_number' => ['nullable', 'string', 'max:60'],
            'currency' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', array_keys(SuiteWorkspace::CURRENCIES))],
            'timezone' => ['nullable', 'string', 'max:64'],
            'fiscal_month_start' => ['sometimes', 'integer', 'between:1,12'],
        ]);

        $workspace = $workspaces->update($context->workspace(), $context->member(), $validated);

        return response()->json(['workspace' => $this->workspacePayload($workspace, $workspaces)]);
    }

    public function members(SuiteContext $context, WorkspaceService $workspaces): JsonResponse
    {
        $members = SuiteMember::query()
            ->with('user', 'inviter')
            ->where('workspace_id', $context->id())
            ->orderByRaw("case role when 'owner' then 0 when 'admin' then 1 when 'manager' then 2 when 'agent' then 3 else 4 end")
            ->get();

        $acting = $context->member();

        return response()->json([
            'data' => $members->map(fn (SuiteMember $member): array => [
                'id' => (int) $member->id,
                'user_id' => (int) $member->user_id,
                'name' => $member->user?->name,
                'avatar_url' => $member->user?->avatar_url,
                'role' => $member->role,
                'status' => $member->status,
                'job_title' => $member->job_title,
                'app_roles' => $member->app_roles ?? [],
                'invited_by' => $member->inviter?->name,
                'joined_at' => $member->joined_at?->toIso8601String(),
                'is_self' => (int) $member->user_id === (int) $acting->user_id,
            ])->values(),
            'seats' => $workspaces->seats($context->workspace()),
        ]);
    }

    public function invite(Request $request, SuiteContext $context, WorkspaceService $workspaces): JsonResponse
    {
        $validated = $this->inviteRules($request);

        $member = $workspaces->invite(
            $context->workspace(),
            $context->member(),
            $validated['phone'] ?? null,
            $validated['username'] ?? null,
            $validated['role'],
            $validated['job_title'] ?? null,
        );

        return response()->json(['member' => $this->memberPayload($member)], 201);
    }

    public function updateMember(
        Request $request,
        SuiteContext $context,
        WorkspaceService $workspaces,
        int $member,
    ): JsonResponse {
        $target = $this->findMember($context, $member);

        $validated = $request->validate([
            'role' => ['sometimes', 'string', 'in:'.implode(',', SuiteMember::ROLES)],
            'job_title' => ['nullable', 'string', 'max:120'],
            'app_roles' => ['sometimes', 'array'],
            'app_roles.*' => ['nullable', 'string', 'in:'.implode(',', SuiteMember::ROLES)],
        ]);

        $acting = $context->member();

        if (array_key_exists('role', $validated) || array_key_exists('job_title', $validated)) {
            $target = $workspaces->updateRole(
                $context->workspace(),
                $acting,
                $target,
                $validated['role'] ?? $target->role,
                $validated['job_title'] ?? null,
            );
        }

        if (array_key_exists('app_roles', $validated)) {
            $target = $workspaces->updateAppRoles(
                $context->workspace(),
                $acting,
                $target,
                (array) $validated['app_roles'],
            );
        }

        return response()->json(['member' => $this->memberPayload($target)]);
    }

    public function removeMember(
        SuiteContext $context,
        WorkspaceService $workspaces,
        int $member,
    ): JsonResponse {
        $target = $this->findMember($context, $member);

        $workspaces->remove($context->workspace(), $context->member(), $target);

        return response()->json(['message' => 'Seat released.']);
    }

    public function leave(SuiteContext $context, WorkspaceService $workspaces): JsonResponse
    {
        $workspaces->leave($context->workspace(), $context->member());

        return response()->json(['message' => 'You left the workspace.']);
    }

    public function transfer(
        Request $request,
        SuiteContext $context,
        WorkspaceService $workspaces,
    ): JsonResponse {
        $validated = $request->validate([
            'user_id' => ['required', 'integer'],
        ]);

        $next = User::query()->find($validated['user_id']);

        abort_if($next === null, 404, 'No such account.');

        $member = $workspaces->transferOwnership(
            $context->workspace(),
            $context->member(),
            $next,
        );

        return response()->json(['member' => $this->memberPayload($member)]);
    }

    /**
     * Per-app configuration, checked against the vocabulary the app declares
     * rather than stored because a client asked for it.
     */
    public function updateSettings(
        Request $request,
        SuiteContext $context,
        string $app,
    ): JsonResponse {
        if (! SuiteApps::has($app)) {
            return response()->json(['message' => 'Unknown suite app.'], 404);
        }

        $context->require($app, SuiteAccess::ACTION_MANAGE);

        $request->validate([
            'settings' => ['required', 'array'],
            ...SuiteSettings::rules($app),
        ]);

        $settings = SuiteSettings::clean($app, (array) $request->input('settings', []));

        $row = $context->putSettings($app, $settings);

        $stored = is_array($row->settings) ? $row->settings : [];

        return response()->json([
            'app' => $app,
            'settings' => $stored,
            'effective' => SuiteSettings::merged($app, $stored),
            'schema' => SuiteSettings::schemaFor($app),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function inviteRules(Request $request): array
    {
        return $request->validate([
            'phone' => ['required_without:username', 'nullable', 'string', 'max:40'],
            'username' => ['required_without:phone', 'nullable', 'string', 'max:60'],
            'role' => ['required', 'string'],
            'job_title' => ['nullable', 'string', 'max:120'],
        ]);
    }

    private function findMember(SuiteContext $context, int $id): SuiteMember
    {
        $member = SuiteMember::query()
            ->where('workspace_id', $context->id())
            ->whereKey($id)
            ->first();

        abort_if($member === null, 404, 'No seat like that in this workspace.');

        return $member;
    }

    /**
     * @return array<string, mixed>
     */
    private function memberPayload(SuiteMember $member): array
    {
        return [
            'id' => (int) $member->id,
            'user_id' => (int) $member->user_id,
            'name' => $member->user?->name,
            'role' => $member->role,
            'status' => $member->status,
            'job_title' => $member->job_title,
            'app_roles' => $member->app_roles ?? [],
            'joined_at' => $member->joined_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function workspacePayload(SuiteWorkspace $workspace, WorkspaceService $workspaces): array
    {
        return [
            'id' => (int) $workspace->id,
            'name' => $workspace->name,
            'slug' => $workspace->slug,
            'category' => $workspace->category,
            'industry' => $workspace->industry,
            'currency' => $workspace->currency,
            'timezone' => $workspace->timezone,
            'fiscal_month_start' => $workspace->fiscalYearStartMonth(),
            'seats' => $workspaces->seats($workspace),
        ];
    }

    private function requestedWorkspace(Request $request): ?int
    {
        $header = $request->header('X-Atutu-Workspace');
        $value = is_numeric($header) ? (int) $header : $request->integer('workspace_id');

        return $value > 0 ? $value : null;
    }
}
