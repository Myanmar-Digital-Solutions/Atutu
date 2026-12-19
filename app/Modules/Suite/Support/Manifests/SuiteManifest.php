<?php

namespace App\Modules\Suite\Support\Manifests;

use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Users\Models\User;

/**
 * The Business Suite launcher: the workspace switcher and the door to Books, the
 * gold counter, CRM, Desk and the help centre.
 */
final class SuiteManifest extends AbstractMiniAppModule
{
    protected string $slug = 'suite';

    protected string $name = 'Business Suite';

    protected string $description = 'Run your business end to end: books, the counter, customers, tickets and answers.';

    protected string $icon = 'workspace_premium';

    protected string $color = '#334155';

    protected int $position = 41;

    protected string $module = 'Suite';

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'suite', label: 'Business Suite'),
            'workspace' => MiniAppLink::make('workspace', 'suite-workspace', ['workspace_id'], label: 'Workspace'),
            'members' => MiniAppLink::make('members', 'suite-members', [], label: 'Team'),
            'app' => MiniAppLink::make('app', 'suite-app', ['app'], label: 'Suite app'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::prefixed('suite.', 'suite.workspace', ['workspace_id', 'role']),
        ];
    }

    /**
     * @return list<string>
     */
    public function entities(): array
    {
        return ['suite.workspace', 'suite.member'];
    }

    /**
     * The six Suite applications (Books, Gold POS, CRM, Desk, Help Centre, People) are
     * deliberately absent: they are not mini-apps, they are screens inside this tile,
     * reachable through the `suite-app` link above. Listing their slugs here only ever
     * produced silently-skipped cards, because no manifest answers those names.
     *
     * @return list<string>
     */
    public function relatedApps(): array
    {
        return ['vendor', 'wallet', 'calendar', 'attendance', 'guest-requests'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $seats = SuiteMember::query()->where('user_id', $user->id)->count();

        if ($seats === 0) {
            return $this->entry('Set up a workspace', StatusTone::NEUTRAL);
        }

        return $seats === 1
            ? $this->entry('1 workspace', StatusTone::NEUTRAL)
            : $this->entry($seats.' workspaces', StatusTone::NEUTRAL);
    }
}
