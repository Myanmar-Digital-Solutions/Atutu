<?php

namespace App\Modules\Shop\Support\Manifests;

use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Shop\Models\Product;
use App\Modules\Users\Models\User;

/**
 * Books tile over the same digital storefront, filtered to ebooks.
 */
final class BooksManifest extends AbstractMiniAppModule
{
    protected string $slug = 'books';

    protected string $name = 'Books';

    protected string $description = 'Ebooks to download and read anywhere.';

    protected string $icon = 'menu_book';

    protected string $color = '#92400E';

    protected int $position = 3;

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
            'home' => MiniAppLink::make('home', 'digital-store', ['type'], 'Books', ['type' => Product::TYPE_EBOOK]),
            'library' => MiniAppLink::make('library', 'library', ['order_id'], 'My books'),
        ];
    }

    public function entities(): array
    {
        return ['shop.product'];
    }

    public function relatedApps(): array
    {
        return ['learning', 'music', 'wallet'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $count = Product::query()->active()->where('product_type', Product::TYPE_EBOOK)->count();

        return $count > 0 ? $this->entry($this->count($count, 'book'), StatusTone::NEUTRAL) : null;
    }
}
