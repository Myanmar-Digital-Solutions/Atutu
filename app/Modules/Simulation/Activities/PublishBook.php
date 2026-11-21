<?php

namespace App\Modules\Simulation\Activities;

use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\Publisher;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Simulation\Activities\Concerns\Shopfront;
use App\Modules\Simulation\Activities\Concerns\Townsquare;
use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Support\ActivityOutcome;
use App\Modules\Simulation\Support\Needs;
use App\Modules\Simulation\Support\SimContext;
use Illuminate\Support\Str;

/**
 * A publishing house or a freelance writer puts a title out and sells a copy.
 *
 * Shop has no authoring service a member would click through — the catalogue is
 * written by admins and vendors — so the release is a listing row, and the sale
 * runs through the same checkout a member hits. That split is what keeps the
 * ledger honest: only the money leg is a service call.
 */
class PublishBook extends SimActivity
{
    use Shopfront;
    use Townsquare;

    /** @var array<string, list<string>> */
    private const TITLES = [
        'book publisher' => [
            'Bagan Chronicles',
            'Mandalay Days',
            'Ayeyarwady Stories',
            'Monsoon Letters',
            'Yangon Tram Maps',
            'Shwe Lake Notes',
        ],
        'writer' => [
            'Notes from a Tea Shop',
            'The Longyi Diaries',
            'Poems for the Ferry',
            'Letters to Hpa-An',
            'A Student of Silence',
            'Rain on the Zipline',
        ],
    ];

    public function key(): string
    {
        return 'work.book.publish';
    }

    public function title(): string
    {
        return 'publish a book';
    }

    public function category(): string
    {
        return SimAction::CATEGORY_WORK;
    }

    public function module(): ?string
    {
        return 'shop';
    }

    /**
     * @return list<string>
     */
    public function professions(): array
    {
        return ['book publisher', 'writer'];
    }

    public function earns(): bool
    {
        return true;
    }

    public function minutes(): int
    {
        return 90;
    }

    /**
     * @return array<string, float>
     */
    public function satisfies(): array
    {
        return [Needs::MONEY => 12, Needs::GROWTH => 12, Needs::SOCIAL => 4];
    }

    /**
     * @return array<string, float>
     */
    public function traits(): array
    {
        return ['curious' => .85, 'frugal' => .6];
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    public function hours(): array
    {
        return [[9, 19]];
    }

    public function estimateGain(SimCitizen $citizen, SimContext $ctx): int
    {
        return 8000;
    }

    public function blocked(SimCitizen $citizen, SimContext $ctx): ?string
    {
        if ($this->usedToday($citizen, $ctx) >= 1) {
            return 'One new title a day.';
        }

        if ($this->press($citizen) === null) {
            return 'No press is registered.';
        }

        return $this->counter($citizen, Vendor::TYPE_SHOP) === null ? 'No shopfront to sell from.' : null;
    }

    public function perform(SimCitizen $citizen, SimContext $ctx): ActivityOutcome
    {
        $press = $this->press($citizen);
        $vendor = $this->counter($citizen, Vendor::TYPE_SHOP);

        if ($press === null || $vendor === null || $citizen->user === null) {
            return ActivityOutcome::skipped($this->title(), 'Nothing could be released.');
        }

        $book = $this->release($citizen, $press, $vendor, $ctx);
        $reader = $this->friend($citizen, $ctx);
        $soldTo = null;
        $order = null;

        if ($reader?->user !== null && $this->buyerCanPay($reader, $this->askingPrice($book), $ctx)) {
            $sale = $this->sellTo($reader, $ctx, $book);

            if ($sale !== null) {
                [$order, $book] = $sale;
                $soldTo = $reader->user->displayName();
            }
        }

        return ActivityOutcome::acted(
            title: $soldTo === null
                ? 'published '.$book->name
                : 'published '.$book->name.' and sold a copy to '.$soldTo,
            entityType: Order::class,
            entityId: $order?->id,
            counterpartyUserId: $soldTo === null ? null : $reader?->user_id,
            durationMinutes: $this->minutes(),
            satisfied: $this->satisfies(),
            metadata: [
                'subject' => $book->name,
                'press' => $press->name,
                'reader' => $soldTo,
                'paid' => $order === null ? 0 : (int) $order->total,
            ],
        );
    }

    private function press(SimCitizen $citizen): ?Publisher
    {
        if ($citizen->user === null) {
            return null;
        }

        return Publisher::query()->where('user_id', $citizen->user->id)->first();
    }

    /**
     * A thin catalogue gets a new title; otherwise the next one off the shelf.
     */
    private function release(
        SimCitizen $citizen,
        Publisher $press,
        Vendor $vendor,
        SimContext $ctx,
    ): Product {
        $books = Product::query()->where('vendor_id', $vendor->id)->where('product_type', Product::TYPE_EBOOK);
        $count = (clone $books)->count();
        $existing = $count === 0 ? null : $this->goods($vendor, $ctx, 'title');

        if ($existing !== null && $count >= 3) {
            return $existing;
        }

        $profession = (string) $citizen->personaValue('profession', 'book publisher');
        $titles = self::TITLES[$profession] ?? self::TITLES['book publisher'];
        $name = (string) ($ctx->rng->pick('book:'.$vendor->id, $titles) ?? 'Monsoon Letters');
        $slug = 'sim-book-'.$vendor->id.'-'.($count + 1).'-'.Str::slug(Str::limit($name, 40, ''));

        return Product::query()->create([
            'vendor_id' => $vendor->id,
            'publisher_id' => $press->id,
            'name' => $name,
            'slug' => $slug,
            'product_type' => Product::TYPE_EBOOK,
            'description' => 'Released by '.$press->name.'. '.$citizen->user->displayName().' on the cover.',
            'price' => $ctx->rng->between('book-price:'.$vendor->id, 2500, 7500),
            'currency' => (string) config('atutu.shop.currency', 'MMK'),
            'digital_path' => 'ebooks/'.$slug.'.pdf',
            'digital_file_name' => $slug.'.pdf',
            'digital_mime' => 'application/pdf',
            'digital_size' => $ctx->rng->between('book-size:'.$vendor->id, 400000, 3000000),
            'track_stock' => false,
            'stock_quantity' => 0,
            'is_active' => true,
        ]);
    }
}
