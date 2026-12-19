<?php

namespace App\Modules\Authorization\Support;

use App\Modules\Authorization\Models\Permission;
use App\Modules\Authorization\Models\RolePermission;
use App\Modules\Authorization\Models\UserPermission;
use App\Modules\Suite\Models\SuiteMember;
use Illuminate\Support\Facades\Cache;

/**
 * The decision point for granular permissions.
 *
 * Order of authority, top wins:
 *   1. Ownership — the workspace owner holds everything.
 *   2. Deny — a live per-seat deny beats any grant.
 *   3. Allow — a live per-seat allow beats any role grant.
 *   4. Role grant — the workspace's grant matrix for the seat's app role.
 *   5. Tier baseline — with no grant matrix at all for the permission, managers
 *      and above hold it by default, matching what the five-tier floor already
 *      implied. A workspace that grants nothing granular loses nothing.
 */
final class PermissionResolver
{
    public function allows(SuiteMember $member, string $app, string $key): bool
    {
        if ($member->role === SuiteMember::ROLE_OWNER) {
            return true;
        }

        $permission = $this->permission($app, $key);

        if ($permission === null) {
            // An unknown permission denies, so a code typo cannot silently open doors.
            return false;
        }

        $overrides = $this->overrides($member->workspace_id, $member->id, $permission->id);

        if (in_array(UserPermission::EFFECT_DENY, $overrides, true)) {
            return false;
        }

        if (in_array(UserPermission::EFFECT_ALLOW, $overrides, true)) {
            return true;
        }

        $grantedRoles = $this->grantedRoles($member->workspace_id, $app, $permission->id);

        if ($grantedRoles === null) {
            return $member->canInApp($app, SuiteMember::ROLE_MANAGER);
        }

        return in_array($member->roleFor($app), $grantedRoles, true);
    }

    /**
     * Whether a seat may act on a permission, given what this workspace has
     * actually configured.
     *
     * `allows()` is the whole rule, and its last resort when nothing is granted is
     * manager-and-above. Applying that to a workspace that never opened the
     * permissions screen would lock an agent out of a button they used yesterday
     * simply because a new key appeared in the catalogue. So an unconfigured key
     * leaves the app's own role floor in charge: grants and overrides narrow or
     * widen that floor, they do not replace it silently.
     */
    public function permits(SuiteMember $member, string $app, string $key): bool
    {
        return ! $this->isConfigured($member, $app, $key) || $this->allows($member, $app, $key);
    }

    /**
     * Has this workspace said anything — as a role grant or a per-seat override —
     * about this permission?
     */
    public function isConfigured(SuiteMember $member, string $app, string $key): bool
    {
        $permission = $this->permission($app, $key);

        if ($permission === null) {
            return false;
        }

        if ($this->overrides($member->workspace_id, $member->id, $permission->id) !== []) {
            return true;
        }

        return RolePermission::query()
            ->where('workspace_id', $member->workspace_id)
            ->where('app', $app)
            ->where('permission_id', $permission->id)
            ->exists();
    }

    /**
     * The catalogue row for one `app.key`, cached briefly.
     */
    private function permission(string $app, string $key): ?Permission
    {
        $key = mb_strtolower(trim($key));

        $row = Cache::remember('suite_permissions:'.$app.'.'.$key, now()->addMinutes(10), function () use ($app, $key): ?array {
            return Permission::query()
                ->where('app', $app)
                ->whereRaw('lower(`key`) = ?', [$key])
                ->first()
                ?->getAttributes();
        });

        return $row === null ? null : (new Permission())->newFromBuilder($row);
    }

    /**
     * @return list<string>
     */
    private function overrides(int $workspaceId, int $memberId, int $permissionId): array
    {
        return UserPermission::query()
            ->where('workspace_id', $workspaceId)
            ->where('member_id', $memberId)
            ->where('permission_id', $permissionId)
            ->get()
            ->filter(fn (UserPermission $override) => $override->isLive())
            ->map(fn (UserPermission $override) => $override->effect)
            ->values()
            ->all();
    }

    /**
     * The roles explicitly granted a permission in one workspace, or null when the
     * workspace has configured nothing for it (the tier-baseline signal).
     *
     * @return list<string>|null
     */
    private function grantedRoles(int $workspaceId, string $app, int $permissionId): ?array
    {
        $roles = RolePermission::query()
            ->where('workspace_id', $workspaceId)
            ->where('app', $app)
            ->where('permission_id', $permissionId)
            ->pluck('role')
            ->all();

        return $roles === [] ? null : array_values($roles);
    }
}
