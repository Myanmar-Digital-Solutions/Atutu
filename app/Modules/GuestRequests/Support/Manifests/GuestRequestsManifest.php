<?php

namespace App\Modules\GuestRequests\Support\Manifests;

use App\Modules\GuestRequests\Models\GuestRequest;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * Guest and service requests a member files for staff to answer.
 *
 * Nested by design: the mobile launcher carries it in the Essential Apps rail
 * (`_essentialApps`), which opens `GuestRequestsPage`, and staff work the same rows
 * from the admin board. It is not a launcher tile because the web shell has no screen
 * for it and a tile would render a placeholder.
 */
final class GuestRequestsManifest extends AbstractMiniAppModule
{
    protected string $slug = 'guest-requests';

    protected string $name = 'Service requests';

    protected string $description = 'Guest and service requests for staff to answer.';

    protected string $icon = 'receipt_long';

    protected string $color = '#F59E0B';

    protected int $position = 66;

    protected string $module = 'GuestRequests';

    protected bool $tile = false;

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'guest-requests', label: 'Service requests'),
            'request' => MiniAppLink::make('request', 'guest-request', ['request_id'], label: 'Request'),
            'board' => MiniAppLink::make('board', 'guest-request-board', label: 'Requests board'),
        ];
    }

    /**
     * @return list<string>
     */
    public function entities(): array
    {
        return ['guest_request.request'];
    }

    /**
     * @return list<string>
     */
    public function relatedApps(): array
    {
        return ['suite', 'businesses', 'chat'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $open = GuestRequest::query()
            ->where('user_id', $user->id)
            ->whereIn('status', [GuestRequest::STATUS_OPEN, GuestRequest::STATUS_IN_PROGRESS])
            ->count();

        if ($open === 0) {
            return null;
        }

        return $this->entry($this->count($open, 'open request'), StatusTone::INFO, $open);
    }
}
