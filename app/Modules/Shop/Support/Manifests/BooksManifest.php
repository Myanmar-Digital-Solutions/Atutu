<?php

namespace App\Modules\Shop\Support\Manifests;

use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Shop\Models\Product;
use App\Modules\Users\Models\User;

/**
 * Books: a shelved storefront over ebook products, with its own reader, author
 * directory and free-claim shelf. The Music app shares the catalogue but not the
 * screens, because reading a book and playing a song are different errands.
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
            'home' => MiniAppLink::make('home', 'books-home', label: 'Books'),
            'shelf' => MiniAppLink::make('shelf', 'books-shelf', ['slug'], label: 'Shelf'),
            'book' => MiniAppLink::make('book', 'book', ['id'], label: 'Book'),
            'reader' => MiniAppLink::make('reader', 'book-reader', ['id', 'page'], label: 'Reader'),
            'authors' => MiniAppLink::make('authors', 'books-authors', label: 'Authors'),
            'author' => MiniAppLink::make('author', 'books-author', ['author'], label: 'Author'),
            'library' => MiniAppLink::make('library', 'library', ['order_id'], label: 'My books'),
            'publish' => MiniAppLink::make('publish', 'author-studio', label: 'Publish a book'),
            // The reading half of the tile: borrowing, serials, the saved-offline ledger and
            // the paper copy. Each screen is reachable by name from a notification, so the
            // keys here are the contract the deep links are written against.
            'read' => MiniAppLink::make('read', 'ebook-reader', ['id', 'page'], label: 'Read'),
            'shelf_mine' => MiniAppLink::make('shelf_mine', 'ebook-shelf', label: 'My shelf'),
            'rentals' => MiniAppLink::make('rentals', 'ebook-rentals', label: 'Borrowed books'),
            'rental_plans' => MiniAppLink::make('rental_plans', 'ebook-rental-plans', label: 'Borrowing rates'),
            'borrow' => MiniAppLink::make('borrow', 'ebook-rental-quote', ['id'], label: 'Borrow this book'),
            'serials' => MiniAppLink::make('serials', 'ebook-series', ['kind'], label: 'Chapter serials'),
            'run' => MiniAppLink::make('run', 'ebook-series-detail', ['id'], label: 'Serial'),
            'episode' => MiniAppLink::make('episode', 'ebook-episode', ['id'], label: 'Chapter'),
            'updates' => MiniAppLink::make('updates', 'ebook-updates', label: 'New chapters'),
            'magazines' => MiniAppLink::make('magazines', 'ebook-series', label: 'Magazines', defaults: ['kind' => 'magazine']),
            'cartoons' => MiniAppLink::make('cartoons', 'ebook-series', label: 'Cartoons', defaults: ['kind' => 'comic']),
            'audio' => MiniAppLink::make('audio', 'ebook-audio', ['id'], label: 'Listen'),
            'offline' => MiniAppLink::make('offline', 'ebook-offline', label: 'Saved for offline'),
            'reading_setup' => MiniAppLink::make('reading_setup', 'ebook-reader-settings', label: 'Reading setup'),
            'print_edition' => MiniAppLink::make('print_edition', 'ebook-print', ['id'], label: 'Paper copy'),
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
