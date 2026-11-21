<?php

namespace App\Modules\PointBid\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;

class PointBidHiddenPriceEntry extends Model
{
    public const KIND_RECORDED = 'recorded';

    public const KIND_VOIDED = 'voided';

    public $timestamps = false;

    protected $table = 'pointbid_hidden_price_entries';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'pointbid_private_transaction_id',
        'kind',
        'price',
        'currency',
        'recorded_by',
        'created_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'price_encrypted',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    public function getPriceAttribute(): ?int
    {
        $encrypted = $this->attributes['price_encrypted'] ?? null;

        return $encrypted === null ? null : (int) Crypt::decryptString($encrypted);
    }

    public function setPriceAttribute(?int $value): void
    {
        $this->attributes['price_encrypted'] = $value === null
            ? null
            : Crypt::encryptString((string) $value);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(PointBidPrivateTransaction::class, 'pointbid_private_transaction_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
