<?php

namespace App\Modules\MiniApps\Support\Manifests;

use App\Modules\MiniApps\Models\Promotion;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\MiniAppSearch;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * Deals pushed by businesses around the member.
 */
final class PromotionsManifest extends AbstractMiniAppModule
{
    protected string $slug = 'promotions';

    protected string $name = 'Promotions';

    protected string $description = 'Deals and offers near you.';

    protected string $icon = 'offer';

    protected string $color = '#EE5A24';

    protected int $position = 5;

    protected string $module = 'MiniApps';

    public function consumes(): array
    {
        return ['notifications.send'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'promotions', label: 'Promotions'),
            'promotion' => MiniAppLink::make('promotion', 'promotion', ['id', 'promotion_id'], label: 'Promotion'),
        ];
    }

    /**
     * @return list<MiniAppSearch>
     */
    public function searches(): array
    {
        return [
            MiniAppSearch::make(
                'promotions',
                'Promotions',
                Promotion::class,
                ['title', 'description', 'code'],
                'promotion',
                'title',
                ['promotion_id' => 'id'],
                'discount_label',
                'visible',
            ),
        ];
    }

    public function entities(): array
    {
        return ['mini_app.promotion'];
    }

    public function relatedApps(): array
    {
        return ['nearby', 'restaurants', 'coupons'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $count = Promotion::query()->active()->count();

        return $count > 0 ? $this->entry($this->count($count, 'offer'), StatusTone::NEUTRAL) : null;
    }
}
