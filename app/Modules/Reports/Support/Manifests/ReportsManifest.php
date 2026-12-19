<?php

namespace App\Modules\Reports\Support\Manifests;

use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Reports\Models\Report;
use App\Modules\Users\Models\User;

/**
 * Safety reports a member files against content, members or businesses.
 */
final class ReportsManifest extends AbstractMiniAppModule
{
    protected string $slug = 'reports';

    protected string $name = 'Reports';

    protected string $description = 'Reports you filed and how they were resolved.';

    protected string $icon = 'shield';

    protected string $color = '#B91C1C';

    protected int $position = 62;

    protected string $module = 'Reports';

    protected bool $tile = false;

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'report', label: 'Reports'),
            'report' => MiniAppLink::make('report', 'report', ['report_id', 'status'], label: 'Report'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::prefixed('report.', 'reports.report', ['report_id', 'status']),
        ];
    }

    public function entities(): array
    {
        return ['report.case'];
    }

    public function relatedApps(): array
    {
        return ['moments', 'marketplace', 'lost-found'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $open = Report::query()
            ->where('reporter_id', $user->id)
            ->whereIn('status', [Report::STATUS_OPEN, Report::STATUS_REVIEWING])
            ->count();

        if ($open === 0) {
            return null;
        }

        return $this->entry($this->count($open, 'open report'), StatusTone::INFO, $open);
    }
}
