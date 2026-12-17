<?php

namespace App\Modules\Legal\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The kinds of work a lawyer takes, as the lawyer names them.
 */
class LegalCategory extends Model
{
    protected $table = 'legal_categories';

    /**
     * @var list<string>
     */
    protected $fillable = ['slug', 'name', 'requires_court', 'sort_order', 'is_active'];

    protected function casts(): array
    {
        return [
            'requires_court' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * @return array<string, string>
     */
    public static function slugs(): array
    {
        return static::query()
            ->active()
            ->orderBy('sort_order')
            ->pluck('name', 'slug')
            ->all();
    }

    public static function requiresCourt(string $slug): bool
    {
        return (bool) static::query()->where('slug', $slug)->value('requires_court');
    }
}
