<?php

namespace App\Modules\Shop\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShopReturnEvent extends Model
{
    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['shop_return_request_id', 'status', 'note', 'actor_id', 'created_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(ShopReturnRequest::class, 'shop_return_request_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(\App\Modules\Users\Models\User::class, 'actor_id');
    }
}
