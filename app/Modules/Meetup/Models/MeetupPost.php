<?php

namespace App\Modules\Meetup\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MeetupPost extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'group_id',
        'event_id',
        'parent_id',
        'author_user_id',
        'body',
        'media',
        'is_pinned',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'media' => 'array',
            'is_pinned' => 'boolean',
            'removed_at' => 'datetime',
        ];
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(MeetupGroup::class, 'group_id');
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(MeetupEvent::class, 'event_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_user_id');
    }

    public function replies(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->latest('id');
    }

    public function reactions(): HasMany
    {
        return $this->hasMany(MeetupPostReaction::class, 'post_id');
    }

    public function scopeTopLevel(Builder $query): Builder
    {
        return $query->whereNull('parent_id');
    }

    public function scopeVisible(Builder $query): Builder
    {
        return $query->whereNull('removed_at');
    }

    /**
     * A removed post keeps its body out of every payload but stays in the thread so its
     * replies still have something to hang from.
     */
    public function isRemoved(): bool
    {
        return $this->removed_at !== null;
    }
}
