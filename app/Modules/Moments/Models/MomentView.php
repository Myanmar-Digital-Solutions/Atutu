<?php

namespace App\Modules\Moments\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One member having opened one moment. Reopening refreshes `viewed_at` rather than
 * adding a row, so `moments.views_count` counts people, not reads.
 */
class MomentView extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'moment_id',
        'user_id',
        'viewed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'viewed_at' => 'datetime',
        ];
    }

    public function moment(): BelongsTo
    {
        return $this->belongsTo(Moment::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
