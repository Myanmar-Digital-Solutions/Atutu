<?php

namespace App\Modules\HireMe\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HireInvoiceSession extends Model
{
    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'invoice_id',
        'session_id',
        'amount',
        'created_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(HireInvoice::class);
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(HireJobSession::class);
    }
}
