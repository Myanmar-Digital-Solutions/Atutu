<?php

namespace App\Modules\PublicServices\Support\Manifests;

use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\MiniAppSearch;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\PublicServices\Models\PublicService;
use App\Modules\Users\Models\User;

/**
 * Government procedures: what to bring, what it costs and where to go.
 */
final class PublicServicesManifest extends AbstractMiniAppModule
{
    protected string $slug = 'public-services';

    protected string $name = 'Public Services';

    protected string $description = 'Government services, required documents and office contacts.';

    protected string $icon = 'account_balance';

    protected string $color = '#B45309';

    protected int $position = 35;

    protected string $module = 'PublicServices';

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'public-services', label: 'Public Services'),
            'service' => MiniAppLink::make('service', 'public-services', ['id', 'service_id'], label: 'Service'),
        ];
    }

    /**
     * @return list<MiniAppSearch>
     */
    public function searches(): array
    {
        return [
            MiniAppSearch::make(
                'services',
                'Public services',
                PublicService::class,
                ['name', 'name_myanmar', 'summary', 'description'],
                'service',
                'name',
                ['service_id' => 'id'],
                'category',
                'active',
            ),
        ];
    }

    public function entities(): array
    {
        return ['public_service.service'];
    }

    public function relatedApps(): array
    {
        return ['locations', 'bills', 'dictionary'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $count = PublicService::query()->active()->count();

        return $count > 0 ? $this->entry($this->count($count, 'service'), StatusTone::NEUTRAL) : null;
    }
}
