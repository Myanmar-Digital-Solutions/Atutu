<?php

namespace App\Modules\Authorization\Services;

use App\Modules\Authorization\Models\Permission;
use App\Modules\Authorization\Models\RolePermission;
use App\Modules\Authorization\Models\UserPermission;
use App\Modules\Authorization\Support\PermissionCatalog;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use Illuminate\Support\Facades\Date;

class PermissionService
{
    /**
     * Sync the catalogue from code: inserts missing rows, deletes rows no code
     * references any more. Never touches grants, which reference permission ids.
     */
    public function syncCatalogue(): void
    {
        $catalogue = PermissionCatalog::all();

        $existing = Permission::query()->get()->keyBy(
            fn (Permission $permission) => $permission->app.'.'.mb_strtolower($permission->key),
        );

        foreach ($catalogue as $app => $permissions) {
            foreach ($permissions as $key => $label) {
                $normalized = mb_strtolower($key);

                if ($existing->has($app.'.'.$normalized)) {
                    $existing->pull($app.'.'.$normalized)->fill(['label' => $label])->save();

                    continue;
                }

                Permission::query()->firstOrCreate(
                    ['app' => $app, 'key' => mb_strtolower($key)],
                    ['label' => $label, 'is_system' => true],
                );
            }
        }

        $existing->each(fn (Permission $permission) => $permission->delete());
    }

    public function grant(SuiteWorkspace $workspace, string $app, string $role, string $key, ?SuiteMember $grantedBy = null): RolePermission
    {
        $permission = $this->permission($app, $key);

        $row = RolePermission::query()->firstOrNew([
            'workspace_id' => $workspace->id,
            'app' => $app,
            'role' => $role,
            'permission_id' => $permission->id,
        ]);

        $row->granted_by_member_id = $grantedBy?->id;
        $row->save();

        return $row;
    }

    public function revoke(SuiteWorkspace $workspace, string $app, string $role, string $key): void
    {
        $permission = $this->permission($app, $key);

        RolePermission::query()
            ->where('workspace_id', $workspace->id)
            ->where('app', $app)
            ->where('permission_id', $permission->id)
            ->where('role', $role)
            ->delete();
    }

    /**
     * Set or clear a per-seat override. Passing null clears any override.
     */
    public function override(SuiteWorkspace $workspace, SuiteMember $member, string $app, string $key, ?string $effect, ?SuiteMember $grantedBy = null): ?UserPermission
    {
        if ($effect !== null && ! in_array($effect, UserPermission::EFFECTS, true)) {
            throw new \InvalidArgumentException('Effect must be allow or deny.');
        }

        $permission = $this->permission($app, $key);

        $row = UserPermission::query()->firstOrNew([
            'workspace_id' => $workspace->id,
            'member_id' => $member->id,
            'permission_id' => $permission->id,
        ]);

        if ($effect === null) {
            if ($row->exists) {
                $row->delete();
            }

            return null;
        }

        $row->effect = $effect;
        $row->granted_by_member_id = $grantedBy?->id;
        $row->save();

        return $row;
    }

    public function overrideWithExpiry(SuiteWorkspace $workspace, SuiteMember $member, string $app, string $key, string $effect, \DateTimeInterface $expiresAt): UserPermission
    {
        $row = $this->override($workspace, $member, $app, $key, $effect);

        if ($row === null) {
            throw new \InvalidArgumentException('Override could not be created.');
        }

        $row->forceFill(['expires_at' => Date::instance($expiresAt)])->save();

        return $row;
    }

    private function permission(string $app, string $key): Permission
    {
        $permission = Permission::query()
            ->where('app', $app)
            ->whereRaw('lower(`key`) = ?', [mb_strtolower($key)])
            ->first();

        if ($permission === null) {
            throw new \InvalidArgumentException(sprintf('Unknown permission [%s] for app [%s].', $key, $app));
        }

        return $permission;
    }
}
