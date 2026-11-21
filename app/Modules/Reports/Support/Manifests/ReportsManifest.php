<?php

namespace App\Modules\Reports\Support\Manifests;

use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;

/**
 * Safety reports a member files against content, members or businesses.
 */
final class ReportsManifest extends AbstractMiniAppModule
{
    protected string $slug = 'reports';

    protected string $name = 'Reports';

    protected string $description = 'Reports you filed and how they were resolved.';

    protected string $icon = 'shield';

    protected string $color = '#DC2626';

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
}
