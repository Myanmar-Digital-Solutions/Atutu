<?php

namespace App\Modules\Trade\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class TradeSanctionsEntry extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'normalized_name',
        'aliases',
        'country_code',
        'list_source',
        'reference',
        'is_active',
        'created_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'aliases' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public static function normalize(string $name): string
    {
        $value = Str::ascii(Str::lower(trim($name)));

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $value));
    }

    /**
     * @return list<string>
     */
    public function normalizedAliases(): array
    {
        return array_values(array_filter(array_map(
            fn ($alias) => self::normalize((string) $alias),
            (array) ($this->aliases ?? []),
        )));
    }
}
