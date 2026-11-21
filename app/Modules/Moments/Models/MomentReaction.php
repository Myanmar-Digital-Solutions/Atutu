<?php

namespace App\Modules\Moments\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MomentReaction extends Model
{
    public const TYPES = ['like', 'love', 'haha', 'wow', 'sad', 'angry'];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'moment_id',
        'user_id',
        'type',
    ];

    public function moment(): BelongsTo
    {
        return $this->belongsTo(Moment::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
