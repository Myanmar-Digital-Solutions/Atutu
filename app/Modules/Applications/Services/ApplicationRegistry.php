<?php

namespace App\Modules\Applications\Services;

use App\Modules\Applications\Models\ApplicationFavorite;
use App\Modules\Applications\Models\OrganizationApplication;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuiteApps;
use Illuminate\Support\Facades\Date;

/**
 * Enablement decisions for the launcher.
 *
 * The rule is tolerant of history: a workspace whose enablement has never been
 * touched (no row at all) keeps the pre-licensing behaviour — every registered app
 * opens. The moment a workspace has any enablement row, the registry switches to
 * explicit mode and only enabled rows open. That lets licensing roll out per
 * workspace without a flag flip.
 */
class ApplicationRegistry
{
    public function isAvailable(SuiteWorkspace $workspace, string $app): bool
    {
        $row = OrganizationApplication::query()
            ->where('workspace_id', $workspace->id)
            ->where('app', $app)
            ->first();

        if ($row === null) {
            return ! $this->hasEnablementPolicy($workspace);
        }

        return $row->isAvailable();
    }

    /**
     * @return list<string>
     */
    public function enabledApps(SuiteWorkspace $workspace): array
    {
        $registered = SuiteApps::slugs();

        $rows = OrganizationApplication::query()
            ->where('workspace_id', $workspace->id)
            ->get()
            ->keyBy('app');

        return array_values(array_filter(
            $registered,
            fn (string $app) => $rows->has($app)
                ? $rows[$app]->isAvailable()
                : ! $this->hasEnablementPolicy($workspace),
        ));
    }

    public function enable(SuiteWorkspace $workspace, string $app, ?SuiteMember $actor = null): OrganizationApplication
    {
        SuiteApps::app($app);

        $row = OrganizationApplication::query()->firstOrNew([
            'workspace_id' => $workspace->id,
            'app' => $app,
        ]);

        $row->status = OrganizationApplication::STATUS_ENABLED;
        $row->enabled_at = Date::now();
        $row->disabled_at = null;
        $row->changed_by_member_id = $actor?->id;
        $row->save();

        return $row;
    }

    public function disable(SuiteWorkspace $workspace, string $app, ?SuiteMember $actor = null): OrganizationApplication
    {
        SuiteApps::app($app);

        $row = OrganizationApplication::query()->firstOrNew([
            'workspace_id' => $workspace->id,
            'app' => $app,
        ]);

        $row->status = OrganizationApplication::STATUS_DISABLED;
        $row->disabled_at = Date::now();
        $row->changed_by_member_id = $actor?->id;
        $row->save();

        return $row;
    }

    /**
     * Copy the registry's tolerant default into explicit rows, once.
     *
     * A workspace that has never been asked to choose holds no row and opens every
     * registered app; the first row written flips it into explicit mode, where an
     * app without one stays shut. Writing down what was already in force before the
     * switch that prompted this is what keeps closing one app from silently
     * closing the other five — which matters most for a tenant whose workspace came
     * from the seller backfill and has never seen the launcher.
     */
    public function seedEnablement(SuiteWorkspace $workspace): void
    {
        if ($this->hasEnablementPolicy($workspace)) {
            return;
        }

        foreach (SuiteApps::slugs() as $app) {
            $this->enable($workspace, $app);
        }
    }

    public function favorite(SuiteWorkspace $workspace, int $userId, string $app): ApplicationFavorite
    {
        SuiteApps::app($app);

        return ApplicationFavorite::query()->firstOrCreate([
            'workspace_id' => $workspace->id,
            'user_id' => $userId,
            'app' => $app,
        ]);
    }

    public function unfavorite(SuiteWorkspace $workspace, int $userId, string $app): void
    {
        ApplicationFavorite::query()
            ->where('workspace_id', $workspace->id)
            ->where('user_id', $userId)
            ->where('app', $app)
            ->delete();
    }

    private function hasEnablementPolicy(SuiteWorkspace $workspace): bool
    {
        return OrganizationApplication::query()->where('workspace_id', $workspace->id)->exists();
    }
}
