<?php

namespace App\Modules\DocScan\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A named pile of documents a member keeps together.
 *
 * Folders are one level deep in practice — a scanner library organised three
 * tiers down is a file manager, which is not what someone reaching for a
 * document on a phone wants — but the parent link exists so the shape does not
 * have to change if that turns out to be wrong.
 */
class DocScanFolder extends Model
{

    protected $table = 'docscan_folders';
    /** @var list<string> */
    protected $fillable = [
        'user_id',
        'name',
        'color',
        'parent_id',
        'sort_order',
        'is_active',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('sort_order');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(DocScanDocument::class, 'folder_id');
    }

    public function scopeFor(Builder $query, User $user): Builder
    {
        return $query->where('user_id', $user->id)->where('is_active', true);
    }
}
