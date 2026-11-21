<?php

namespace App\Modules\Mindfulness\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MonkQuestion extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_ANSWERED = 'answered';

    public const STATUS_REJECTED = 'rejected';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_ANSWERED,
        self::STATUS_REJECTED,
    ];

    public const CATEGORIES = [
        'general',
        'sila',
        'samadhi',
        'panna',
        'kamma',
        'meditation',
        'daily_life',
    ];

    protected $table = 'mindfulness_monk_questions';

    protected $fillable = [
        'user_id',
        'question',
        'answer',
        'answered_by',
        'answered_at',
        'status',
        'is_public',
        'category',
    ];

    protected function casts(): array
    {
        return [
            'answered_at' => 'datetime',
            'is_public' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(\App\Modules\Users\Models\User::class);
    }

    public function answerer(): BelongsTo
    {
        return $this->belongsTo(\App\Modules\Users\Models\User::class, 'answered_by');
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    public function scopeAnswered(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ANSWERED)->whereNotNull('answer');
    }

    public function scopePublic(Builder $query): Builder
    {
        return $query->answered()->where('is_public', true);
    }
}
