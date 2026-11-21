<?php

namespace App\Modules\Shop\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MusicPlayEvent extends Model
{
    public const KIND_PREVIEW = 'preview';

    public const KIND_FULL = 'full';

    public const KINDS = [self::KIND_PREVIEW, self::KIND_FULL];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'product_id',
        'vendor_id',
        'user_id',
        'kind',
        'royalty_eligible',
        'ip_hash',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'royalty_eligible' => 'boolean',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function royaltyEntry(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(MusicRoyaltyEntry::class);
    }
}
