<?php

namespace App\Modules\PublicServices\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PublicService extends Model
{
    /**
     * @var array<string, string>
     */
    public const CATEGORIES = [
        'identity' => 'Identity & travel',
        'civil' => 'Civil records',
        'transport' => 'Transport',
        'business' => 'Business',
        'tax' => 'Tax',
        'land' => 'Land & property',
        'police' => 'Police & clearance',
        'social' => 'Social security',
        'health' => 'Health',
        'education' => 'Education',
        'other' => 'Other',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'slug',
        'name',
        'name_myanmar',
        'category',
        'summary',
        'description',
        'fee',
        'fee_note',
        'processing_time',
        'required_documents',
        'steps',
        'office_id',
        'phone',
        'website',
        'is_featured',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'required_documents' => 'array',
            'steps' => 'array',
            'fee' => 'integer',
            'is_featured' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function office(): BelongsTo
    {
        return $this->belongsTo(PublicServiceOffice::class, 'office_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeSearch(Builder $query, string $term): Builder
    {
        $term = trim($term);

        if ($term === '') {
            return $query;
        }

        $needle = '%'.addcslashes($term, '%_\\').'%';

        return $query->where(function (Builder $inner) use ($needle): void {
            $inner->where('name', 'like', $needle)
                ->orWhere('name_myanmar', 'like', $needle)
                ->orWhere('summary', 'like', $needle)
                ->orWhere('description', 'like', $needle)
                ->orWhere('required_documents', 'like', $needle);
        });
    }

    public function categoryLabel(): string
    {
        return self::CATEGORIES[$this->category] ?? ucfirst((string) $this->category);
    }
}
