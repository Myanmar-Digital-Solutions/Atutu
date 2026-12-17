<?php

namespace App\Modules\Shop\Models;

use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    use SoftDeletes;

    public const TYPE_PHYSICAL = 'physical';

    public const TYPE_MUSIC = 'music';

    public const TYPE_EBOOK = 'ebook';

    /**
     * @var list<string>
     */
    public const TYPES = [self::TYPE_PHYSICAL, self::TYPE_MUSIC, self::TYPE_EBOOK];

    public const CONDITION_NEW = 'new';

    public const CONDITION_USED = 'used';

    public const CONDITION_REFURBISHED = 'refurbished';

    /**
     * @var list<string>
     */
    public const CONDITIONS = [self::CONDITION_NEW, self::CONDITION_USED, self::CONDITION_REFURBISHED];

    public const SUBMISSION_PENDING = 'pending';

    public const SUBMISSION_APPROVED = 'approved';

    public const SUBMISSION_REJECTED = 'rejected';

    /**
     * @var list<string>
     */
    public const SUBMISSIONS = [
        self::SUBMISSION_PENDING,
        self::SUBMISSION_APPROVED,
        self::SUBMISSION_REJECTED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'vendor_id',
        'contributor_id',
        'publisher_id',
        'shop_category_id',
        'item_id',
        'name',
        'slug',
        'product_type',
        'description',
        'author_name',
        'pages',
        'language',
        'sku',
        'price',
        'sale_price',
        'sale_ends_at',
        'currency',
        'stock_quantity',
        'track_stock',
        'preparation_minutes',
        'calories',
        'dietary_tags',
        'brand',
        'condition',
        'weight_grams',
        'width_cm',
        'height_cm',
        'length_cm',
        'tags',
        'variant_options',
        'warranty_info',
        'return_policy',
        'image_url',
        'digital_path',
        'digital_file_name',
        'digital_mime',
        'digital_size',
        'duration_seconds',
        'album_title',
        'track_number',
        'release_date',
        'preview_path',
        'preview_mime',
        'preview_size',
        'play_count',
        'full_play_count',
        'is_active',
        'is_featured',
        'submission_status',
        'submitted_at',
        'reviewed_at',
        'reviewed_by',
        'review_note',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'sale_price' => 'integer',
            'sale_ends_at' => 'datetime',
            'stock_quantity' => 'integer',
            'track_stock' => 'boolean',
            'preparation_minutes' => 'integer',
            'calories' => 'integer',
            'dietary_tags' => 'array',
            'weight_grams' => 'integer',
            'width_cm' => 'integer',
            'height_cm' => 'integer',
            'length_cm' => 'integer',
            'tags' => 'array',
            'variant_options' => 'array',
            'pages' => 'integer',
            'digital_size' => 'integer',
            'duration_seconds' => 'integer',
            'track_number' => 'integer',
            'release_date' => 'date',
            'preview_size' => 'integer',
            'play_count' => 'integer',
            'full_play_count' => 'integer',
            'is_active' => 'boolean',
            'is_featured' => 'boolean',
            'contributor_id' => 'integer',
            'reviewed_by' => 'integer',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public function contributor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'contributor_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ShopCategory::class, 'shop_category_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(MarketPriceItem::class, 'item_id');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function publisher(): BelongsTo
    {
        return $this->belongsTo(Publisher::class);
    }

    public function royaltySplits(): HasMany
    {
        return $this->hasMany(ProductRoyaltySplit::class)->orderBy('position')->orderBy('id');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(ProductReview::class);
    }

    public function approvedReviews(): HasMany
    {
        return $this->reviews()->where('status', ProductReview::STATUS_APPROVED);
    }

    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class)->orderBy('position')->orderBy('id');
    }

    public function wishlistItems(): HasMany
    {
        return $this->hasMany(WishlistItem::class);
    }

    public function views(): HasMany
    {
        return $this->hasMany(ProductView::class);
    }

    public function shelves(): BelongsToMany
    {
        return $this->belongsToMany(BookShelf::class, 'book_shelf_product', 'product_id', 'book_shelf_id')
            ->withPivot('position')
            ->withTimestamps();
    }

    public function grants(): HasMany
    {
        return $this->hasMany(ProductGrant::class);
    }

    public function progressRecords(): HasMany
    {
        return $this->hasMany(BookProgress::class);
    }

    public function playEvents(): HasMany
    {
        return $this->hasMany(MusicPlayEvent::class);
    }

    public function musicRoyaltyEntries(): HasMany
    {
        return $this->hasMany(MusicRoyaltyEntry::class);
    }

    public function hasPreview(): bool
    {
        return $this->isDigital()
            && $this->preview_path !== null
            && $this->preview_path !== '';
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class)->orderBy('position')->orderBy('id');
    }

    public function activeVariants(): HasMany
    {
        return $this->variants()->where('is_active', true);
    }

    public function optionGroups(): HasMany
    {
        return $this->hasMany(ProductOptionGroup::class)->orderBy('position')->orderBy('id');
    }

    public function activeOptionGroups(): HasMany
    {
        return $this->optionGroups()->with('activeOptions');
    }

    public function requiresVariant(): bool
    {
        if ($this->isDigital()) {
            return false;
        }

        if ($this->relationLoaded('variants')) {
            return $this->variants->contains(fn (ProductVariant $variant): bool => $variant->is_active);
        }

        return $this->activeVariants()->exists();
    }

    public function variantFor(?int $variantId): ?ProductVariant
    {
        if ($variantId === null) {
            return null;
        }

        return $this->relationLoaded('variants')
            ? $this->variants->firstWhere('id', $variantId)
            : $this->variants()->find($variantId);
    }

    /**
     * Price shown before a variant is chosen.
     */
    public function displayPrice(): int
    {
        if (! $this->requiresVariant()) {
            return $this->effectivePrice();
        }

        $variants = $this->relationLoaded('variants')
            ? $this->variants->where('is_active', true)
            : $this->activeVariants()->get();

        $prices = $variants->map(
            fn (ProductVariant $variant): int => $variant->effectivePrice(),
        )->filter(fn (int $price): bool => $price > 0);

        return $prices->isEmpty() ? $this->effectivePrice() : (int) $prices->min();
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeFeatured(Builder $query): Builder
    {
        return $query->where('is_featured', true);
    }

    public function scopeInStock(Builder $query): Builder
    {
        return $query->where(function (Builder $query): void {
            $query->where(function (Builder $query): void {
                $query->whereNotIn('product_type', [self::TYPE_MUSIC, self::TYPE_EBOOK])
                    ->where(function (Builder $query): void {
                        $query->where('track_stock', false)->orWhere('stock_quantity', '>', 0);
                    });
            })->orWhere(function (Builder $query): void {
                $query->whereIn('product_type', [self::TYPE_MUSIC, self::TYPE_EBOOK])
                    ->whereNotNull('digital_path')
                    ->where('digital_path', '!=', '');
            });
        });
    }

    public function isDigital(): bool
    {
        return in_array($this->product_type, [self::TYPE_MUSIC, self::TYPE_EBOOK], true);
    }

    /**
     * Prepared food is marked available/sold out by the restaurant instead of
     * holding an inventory count, so it must never be decremented or reserved.
     */
    public function tracksStock(): bool
    {
        return ! $this->isDigital() && $this->track_stock !== false;
    }

    public function isMusic(): bool
    {
        return $this->product_type === self::TYPE_MUSIC;
    }

    public function isEbook(): bool
    {
        return $this->product_type === self::TYPE_EBOOK;
    }

    /**
     * A zero-price book is not a discount to be paid with a coupon; it is a title
     * the seller opened up, so access runs through a grant instead of an order.
     */
    public function isFree(): bool
    {
        return $this->isDigital() && $this->effectivePrice() <= 0;
    }

    /**
     * The byline a reader searches and an author page groups by. Royalty splits may
     * carry the same person with a role, but the listing field is what the catalogue
     * shows, so a book with no byline simply has no author rather than a guessed one.
     */
    public function authorLine(): ?string
    {
        $name = trim((string) ($this->author_name ?? ''));

        return $name === '' ? null : $name;
    }

    /**
     * @return array{format: string, pages: int|null, language: string|null}
     */
    public function bookMetadata(): array
    {
        return [
            'format' => $this->digitalMimeIsEpub() ? 'epub' : 'pdf',
            'pages' => $this->pages === null ? null : (int) $this->pages,
            'language' => $this->language,
        ];
    }

    /**
     * Contributor-submitted books are platform owned: the author uploads and
     * earns royalties without registering a seller account.
     */
    public function isContributorBook(): bool
    {
        return $this->vendor_id === null && $this->contributor_id !== null;
    }

    public function isSubmissionApproved(): bool
    {
        return $this->submission_status === null
            || $this->submission_status === self::SUBMISSION_APPROVED;
    }

    /**
     * Whether buyers may see and purchase this product right now.
     */
    public function isOrderable(): bool
    {
        return $this->is_active
            && $this->isSubmissionApproved()
            && ($this->vendor === null || $this->vendor->isActive());
    }

    public function scopeApprovedSubmission(Builder $query): Builder
    {
        return $query->where(function (Builder $query): void {
            $query->whereNull('submission_status')
                ->orWhere('submission_status', self::SUBMISSION_APPROVED);
        });
    }

    public function hasDigitalFile(): bool
    {
        return $this->digital_path !== null && $this->digital_path !== '';
    }

    public function isOnSale(): bool
    {
        if ($this->sale_price === null || (int) $this->sale_price >= (int) $this->price) {
            return false;
        }

        return $this->sale_ends_at === null || $this->sale_ends_at->isFuture();
    }

    public function effectivePrice(): int
    {
        return $this->isOnSale() ? (int) $this->sale_price : (int) $this->price;
    }

    public function inStock(): bool
    {
        if ($this->isDigital()) {
            return $this->hasDigitalFile();
        }

        if (! $this->tracksStock()) {
            return true;
        }

        if ($this->requiresVariant()) {
            $variants = $this->relationLoaded('variants')
                ? $this->variants->where('is_active', true)
                : $this->activeVariants()->get();

            return $variants->contains(fn (ProductVariant $variant): bool => $variant->stock_quantity > 0);
        }

        return $this->stock_quantity > 0;
    }

    /**
     * Buyer-facing file metadata. The storage path is intentionally omitted.
     *
     * @return array<string, mixed>|null
     */
    public function digitalMetadata(): ?array
    {
        if (! $this->isDigital()) {
            return null;
        }

        return [
            'file_name' => $this->digital_file_name,
            'mime' => $this->digital_mime,
            'size' => $this->digital_size,
            'duration_seconds' => $this->duration_seconds,
            'format' => match ($this->product_type) {
                self::TYPE_MUSIC => 'mp3',
                self::TYPE_EBOOK => $this->digitalMimeIsEpub() ? 'epub' : 'pdf',
                default => null,
            },
            'album_title' => $this->album_title,
            'track_number' => $this->track_number,
            'release_date' => optional($this->release_date)->toDateString(),
            'play_count' => (int) $this->play_count,
            'full_play_count' => (int) $this->full_play_count,
            'has_preview' => $this->hasPreview(),
        ];
    }

    public function digitalMimeIsEpub(): bool
    {
        $mime = strtolower((string) $this->digital_mime);
        $name = strtolower((string) $this->digital_file_name);

        return str_contains($mime, 'epub') || str_ends_with($name, '.epub');
    }
}
