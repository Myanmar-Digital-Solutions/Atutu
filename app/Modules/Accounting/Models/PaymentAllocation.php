<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How much of one payment belongs to one document.
 */
class PaymentAllocation extends Model
{
    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'accounting_payment_allocations';

    protected $fillable = ['payment_id', 'document_id', 'amount'];

    protected function casts(): array
    {
        return ['amount' => 'integer'];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'document_id');
    }
}
