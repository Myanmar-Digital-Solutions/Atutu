<?php

namespace App\Modules\Shop\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A free book has to become a library entry somehow, and ownership is already one
 * question elsewhere: paid order or grant. Recording the grant here keeps the
 * reader, My library and the download link on that single path for a zero-price title.
 */
class ProductGrant extends Model
{
    public const SOURCE_FREE = 'free';

    public const SOURCE_ADMIN = 'admin';

    public const SOURCE_PROMO = 'promo';

    /**
     * @var list<string>
     */
    public const SOURCES = [self::SOURCE_FREE, self::SOURCE_ADMIN, self::SOURCE_PROMO];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'product_id',
        'source',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
