<?php

namespace App\Modules\Shop\Support\Manifests;

use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Shop\Models\Product;
use App\Modules\Users\Models\User;

/**
 * Music tiles over the digital storefront, filtered to audio.
 */
final class MusicManifest extends AbstractMiniAppModule
{
    protected string $slug = 'music';

    protected string $name = 'Music';

    protected string $description = 'Buy and stream Myanmar music.';

    protected string $icon = 'music_note';

    protected string $color = '#8B5CF6';

    protected int $position = 2;

    protected string $module = 'Shop';

    public function consumes(): array
    {
        return ['wallet.charge', 'rewards.award', 'chat.share'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'digital-store', ['type'], 'Music', ['type' => Product::TYPE_MUSIC]),
            'library' => MiniAppLink::make('library', 'library', ['order_id'], 'My tracks'),
        ];
    }

    public function entities(): array
    {
        return ['shop.product'];
    }

    public function relatedApps(): array
    {
        return ['books', 'moments', 'wallet'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $count = Product::query()->active()->where('product_type', Product::TYPE_MUSIC)->count();

        return $count > 0 ? $this->entry($this->count($count, 'track'), StatusTone::NEUTRAL) : null;
    }
}
