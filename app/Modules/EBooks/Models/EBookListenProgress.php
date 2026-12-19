<?php

namespace App\Modules\EBooks\Models;

use App\Modules\Shop\Models\Product;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Where the narration stopped. A separate row from `book_progress` because a page bookmark
 * stores a page number, and 3,540 of those is not a page — it is 59 minutes. Folding audio
 * seconds into the page column would make the continue-reading rail report a novel as 400%
 * read.
 */
class EBookListenProgress extends Model
{
    protected $table = 'ebook_listen_progress';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'product_id',
        'file_id',
        'position_seconds',
        'duration_seconds',
        'percent',
        'last_listened_at',
        'completed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position_seconds' => 'integer',
            'duration_seconds' => 'integer',
            'percent' => 'integer',
            'last_listened_at' => 'datetime',
            'completed_at' => 'datetime',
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

    public function file(): BelongsTo
    {
        return $this->belongsTo(EBookFile::class, 'file_id');
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeRecent(Builder $query, int $limit = 8): Builder
    {
        return $query->whereNotNull('last_listened_at')
            ->orderByDesc('last_listened_at')
            ->limit($limit);
    }

    public function isFinished(): bool
    {
        return $this->completed_at !== null || $this->percent >= 100;
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return [
            'product_id' => (int) $this->product_id,
            'file_id' => $this->file_id === null ? null : (int) $this->file_id,
            'position_seconds' => (int) $this->position_seconds,
            'duration_seconds' => $this->duration_seconds === null ? null : (int) $this->duration_seconds,
            'percent' => (int) $this->percent,
            'finished' => $this->isFinished(),
            'last_listened_at' => optional($this->last_listened_at)->toIso8601String(),
        ];
    }
}
