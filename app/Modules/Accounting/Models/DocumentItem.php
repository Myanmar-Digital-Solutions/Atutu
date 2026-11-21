<?php

namespace App\Modules\Accounting\Models;

use App\Modules\MarketPrices\Models\MarketPriceItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One priced line on a document.
 *
 * `item_id` points at the platform item master when the line is something Atutu
 * already knows about; a workspace-specific line stays free text.
 */
class DocumentItem extends Model
{
    protected $table = 'accounting_document_items';

    protected $fillable = [
        'document_id',
        'item_id',
        'line_no',
        'description',
        'unit',
        'quantity',
        'received_quantity',
        'received_on',
        'unit_price',
        'tax_rate_id',
        'expense_account_id',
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
}
