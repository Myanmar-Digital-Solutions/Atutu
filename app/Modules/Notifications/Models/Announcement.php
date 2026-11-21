<?php

namespace App\Modules\Notifications\Models;

use App\Modules\Shared\Models\Concerns\BelongsToWorkspace;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Announcement extends Model
{
    use BelongsToWorkspace;

    public const SCOPE_PLATFORM = 'platform';

    public const SCOPE_WORKSPACE = 'workspace';

    public const AUDIENCE_ALL = 'all';

    public const AUDIENCE_MEMBERS = 'members';

    public const AUDIENCE_APP = 'app';

    protected $table = 'announcements';

    protected $fillable = [
        'scope',
        'audience',
        'app',
        'title',
        'body',
        'published_at',
        'expires_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'published_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeLive(Builder $query): Builder
    {
        return $query
            ->whereNotNull('published_at')
            ->where('published_at', '<=', now())
            ->where(fn (Builder $inner) => $inner
                ->whereNull('expires_at')
                ->orWhere('expires_at', '>', now()));
    }

    public function isLive(): bool
    {
        return $this->published_at !== null
            && $this->published_at->isPast()
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }
}
