<?php

namespace App\Modules\Mindfulness\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MindfulnessItemLike extends Model
{
    protected $table = 'mindfulness_item_likes';

    protected $fillable = [
        'item_id',
        'user_id',
    ];

    protected function casts(): array
    {
        return [
            'item_id' => 'integer',
            'user_id' => 'integer',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(MindfulnessItem::class, 'item_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(\App\Modules\Users\Models\User::class);
    }
}
