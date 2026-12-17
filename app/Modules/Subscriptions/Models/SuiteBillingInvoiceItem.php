<?php

namespace App\Modules\Subscriptions\Models;

use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SuiteBillingInvoiceItem extends Model
{
    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'suite_billing_invoice_items';

    protected $fillable = [
        'description',
        'quantity',
        'unit_price',
        'amount',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_price' => 'integer',
            'amount' => 'integer',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SuiteBillingInvoice::class, 'billing_invoice_id');
    }
}
