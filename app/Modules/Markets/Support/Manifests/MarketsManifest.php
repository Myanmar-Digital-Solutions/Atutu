<?php

namespace App\Modules\Markets\Support\Manifests;

use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Shared\Models\Country;
use App\Modules\Users\Models\User;

/**
 * Country directory, currencies and reference exchange rates.
 *
 * Nested by design: the mobile launcher lists it among the client-side optional apps
 * (`_clientApps`, `_clientAppSlugs`), which opens `MarketsShell`, and market prices
 * link across to it. It is not a launcher tile because the web client has no markets
 * screen to land on.
 */
final class MarketsManifest extends AbstractMiniAppModule
{
    protected string $slug = 'markets';

    protected string $name = 'Markets & FX';

    protected string $description = 'Country directory, currencies and reference exchange rates.';

    protected string $icon = 'trending_up';

    protected string $color = '#4338CA';

    protected int $position = 68;

    protected string $module = 'Markets';

    protected bool $tile = false;

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'markets', label: 'Markets & FX'),
            'directory' => MiniAppLink::make('directory', 'markets-directory', label: 'Country directory'),
            'currencies' => MiniAppLink::make('currencies', 'currencies', label: 'Currencies'),
        ];
    }

    /**
     * @return list<string>
     */
    public function entities(): array
    {
        return ['market.directory', 'market.currency'];
    }

    /**
     * @return list<string>
     */
    public function relatedApps(): array
    {
        return ['market-prices', 'businesses', 'public-services'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $count = Country::query()->count();

        if ($count === 0) {
            return null;
        }

        return $this->entry($this->count($count, 'market'), StatusTone::NEUTRAL);
    }
}
