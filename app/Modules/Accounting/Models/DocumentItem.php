<?php

namespace App\Modules\Accounting\Models;

use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One priced line on a document.
 *
 * `item_id` points at the platform item master when the line is something Atutu
 * already knows about; `accounting_item_id` points at the workspace's own Books
 * catalogue entry, which is where the accounts and the tax came from. Both are
 * recorded and both are historical: the description, unit and price are copied
 * onto the line so an invoice keeps reading the way it was issued even after the
 * catalogue behind it has been renamed or re-priced.
 */
class DocumentItem extends Model
{
    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'accounting_document_items';

    protected $fillable = [
        'document_id',
        'item_id',
        'accounting_item_id',
        'line_no',
        'description',
        'unit',
        'quantity',
        'received_quantity',
        'received_on',
        'unit_price',
        'tax_rate_id',
        'expense_account_id',
        'income_account_id',
        'tax_amount',
        'line_total',
    ];

    protected function casts(): array
    {
        return [
            'line_no' => 'integer',
            'quantity' => 'decimal:3',
            'received_quantity' => 'decimal:3',
            'received_on' => 'date',
            'unit_price' => 'integer',
            'tax_amount' => 'integer',
            'line_total' => 'integer',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'document_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(MarketPriceItem::class, 'item_id');
    }

    public function catalogItem(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'accounting_item_id');
    }

    public function taxRate(): BelongsTo
    {
        return $this->belongsTo(TaxRate::class, 'tax_rate_id');
    }

    /**
     * Which expense account a bill line lands in.
     */
    public function expenseAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'expense_account_id');
    }

    /**
     * Which income account a sale line earns into, when the item it came from has
     * its own rather than the workspace's general Sales Revenue.
     */
    public function incomeAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'income_account_id');
    }

    /**
     * The line as a fresh document would take it.
     *
     * Used when one document becomes another — an estimate into an invoice, an
     * order into a bill, a template into its next run — so the accounts and the
     * catalogue link travel with the line instead of being re-guessed.
     *
     * @return array<string, mixed>
     */
    public function asLine(): array
    {
        return [
            'item_id' => $this->item_id,
            'accounting_item_id' => $this->accounting_item_id,
            'description' => $this->description,
            'unit' => $this->unit,
            'quantity' => $this->quantity,
            'unit_price' => $this->unit_price,
            'tax_rate_id' => $this->tax_rate_id,
            'expense_account_id' => $this->expense_account_id,
            'income_account_id' => $this->income_account_id,
        ];
    }
}
