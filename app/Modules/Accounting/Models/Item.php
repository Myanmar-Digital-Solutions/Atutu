<?php

namespace App\Modules\Accounting\Models;

use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A thing the workspace buys or sells, described once.
 *
 * The item master says what a thing is; this says what it means to the ledger —
 * which account its money lands in, what it is taxed at, what it costs and what
 * it sells for. Those four answers belong to one merchant, so they live here
 * rather than in the shared master.
 */
class Item extends Model
{
    public const KIND_SALES = 'sales';

    public const KIND_PURCHASE = 'purchase';

    public const KIND_BOTH = 'both';

    public const KINDS = [
        self::KIND_SALES,
        self::KIND_PURCHASE,
        self::KIND_BOTH,
    ];

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'accounting_items';

    protected $fillable = [
        'workspace_id',
        'item_id',
        'code',
        'name',
        'kind',
        'track_stock',
        'unit',
        'income_account_id',
        'purchase_account_id',
        'tax_rate_id',
        'sales_price',
        'purchase_price',
        'reorder_point',
        'description',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'sales_price' => 'integer',
            'purchase_price' => 'integer',
            'reorder_point' => 'float',
            'track_stock' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    /**
     * The platform item master entry, when this Books item is one Atutu already
     * knows about. Deliberately not a foreign key: the master lives on the other
     * database, so the link is by id and survives a master row being retired.
     */
    public function master(): BelongsTo
    {
        return $this->belongsTo(MarketPriceItem::class, 'item_id');
    }

    public function incomeAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'income_account_id');
    }

    public function purchaseAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'purchase_account_id');
    }

    public function taxRate(): BelongsTo
    {
        return $this->belongsTo(TaxRate::class, 'tax_rate_id');
    }

    /**
     * Every document line this item has ever been written onto — the reason an
     * item is retired rather than deleted.
     */
    public function lines(): HasMany
    {
        return $this->hasMany(DocumentItem::class, 'accounting_item_id');
    }

    /**
     * The shelf, told as the movements that made it rather than as a number
     * someone last typed.
     */
    public function stockMoves(): HasMany
    {
        return $this->hasMany(StockMove::class, 'accounting_item_id');
    }

    /**
     * Counting stock only makes sense for a thing that is a thing: a service
     * sold by the hour has no shelf to run out of.
     */
    public function isStockable(): bool
    {
        return $this->track_stock;
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function sellsTo(): bool
    {
        return in_array($this->kind, [self::KIND_SALES, self::KIND_BOTH], true);
    }

    public function buysFrom(): bool
    {
        return in_array($this->kind, [self::KIND_PURCHASE, self::KIND_BOTH], true);
    }

    /**
     * The price a new line should start from. A purchase line reads the cost even
     * on a both-sided item, because paying the selling price to your own supplier
     * is not a mistake anyone means to make.
     */
    public function priceFor(string $direction): int
    {
        return $direction === Document::DIRECTION_OUT
            ? (int) $this->purchase_price
            : (int) $this->sales_price;
    }

    /**
     * The account the money this line represents belongs to.
     */
    public function accountIdFor(string $direction): ?int
    {
        $id = $direction === Document::DIRECTION_OUT
            ? $this->purchase_account_id
            : $this->income_account_id;

        return $id === null ? null : (int) $id;
    }
}
