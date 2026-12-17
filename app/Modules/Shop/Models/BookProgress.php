<?php

namespace App\Modules\Shop\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One bookmark per member per book: the page the reader last opened and the share
 * of the file that page represents. `page_count` is stored rather than trusted from
 * the catalogue because the PDF a member downloaded can have a different length than
 * the listing claims.
 */
class BookProgress extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'product_id',
        'page',
        'page_count',
        'percent',
        'completed_at',
        'last_opened_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'page' => 'integer',
            'page_count' => 'integer',
            'percent' => 'integer',
            'completed_at' => 'datetime',
            'last_opened_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function isFinished(): bool
    {
        return $this->completed_at !== null || $this->percent >= 100;
    }
}
