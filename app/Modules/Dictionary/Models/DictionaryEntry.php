<?php

namespace App\Modules\Dictionary\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DictionaryEntry extends Model
{
    /**
     * @var array<string, string>
     */
    public const CATEGORIES = [
        'greetings' => 'Greetings',
        'numbers' => 'Numbers',
        'family' => 'Family',
        'food' => 'Food & drinks',
        'travel' => 'Travel',
        'business' => 'Business',
        'health' => 'Health',
        'nature' => 'Nature',
        'everyday' => 'Everyday',
        'verbs' => 'Verbs',
        'general' => 'General',
    ];

    public const DIRECTIONS = ['auto', 'en', 'my'];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'word',
        'myanmar',
        'myanmar_search',
        'pronunciation',
        'part_of_speech',
        'definition',
        'definition_html',
        'example',
        'example_myanmar',
        'category',
        'synonyms',
        'keywords',
        'source',
        'source_ref',
        'image_path',
        'image_mime',
        'is_featured',
        'frequency',
        'is_curated',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'synonyms' => 'array',
            'keywords' => 'array',
            'is_featured' => 'boolean',
            'is_curated' => 'boolean',
            'frequency' => 'integer',
        ];
    }

    public function favorites(): HasMany
    {
        return $this->hasMany(DictionaryFavorite::class);
    }

    public function favoritedBy(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'dictionary_favorites')
            ->withTimestamps();
    }

    public function scopeSearch(Builder $query, string $term, ?string $direction = null): Builder
    {
        $term = self::normalizeTerm($term);

        if ($term === '') {
            return $query;
        }

        $needle = '%'.self::escapeLike($term).'%';
        $direction = in_array($direction, ['en', 'my'], true) ? $direction : null;

        return $query->where(function (Builder $inner) use ($needle, $direction) {
            if ($direction !== 'my') {
                $inner->where(function (Builder $english) use ($needle) {
                    $english->where('word', 'like', $needle)
                        ->orWhere('pronunciation', 'like', $needle)
                        ->orWhere('keywords', 'like', $needle)
                        ->orWhere('definition', 'like', $needle)
                        ->orWhere('synonyms', 'like', $needle);
                });
            }

            if ($direction !== 'en') {
                $inner->orWhere('myanmar', 'like', $needle)
                    ->orWhere('myanmar_search', 'like', $needle);
            }
        });
    }

    public static function normalizeTerm(string $term): string
    {
        $term = str_replace(["\u{200B}", "\u{200C}", "\u{200D}", "\u{FEFF}"], '', $term);
        $term = preg_replace('/\s+/u', ' ', $term) ?? $term;

        return trim($term);
    }

    public static function containsMyanmar(string $term): bool
    {
        return (bool) preg_match('/[\x{1000}-\x{109F}\x{AA60}-\x{AA7F}]/u', $term);
    }

    private static function escapeLike(string $term): string
    {
        return addcslashes($term, '%_\\');
    }
}
