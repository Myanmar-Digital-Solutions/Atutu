<?php

namespace App\Modules\Shop\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductOptionGroup extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'product_id',
        'name',
        'description',
        'min_select',
        'max_select',
        'is_required',
        'position',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'min_select' => 'integer',
            'max_select' => 'integer',
            'is_required' => 'boolean',
            'position' => 'integer',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function options(): HasMany
    {
        return $this->hasMany(ProductOption::class)->orderBy('position')->orderBy('id');
    }

    public function activeOptions(): HasMany
    {
        return $this->options()->where('is_active', true);
    }

    /**
     * Required groups always demand at least one choice.
     */
    public function minimumSelections(): int
    {
        return $this->is_required ? max(1, (int) $this->min_select) : max(0, (int) $this->min_select);
    }

    public function maximumSelections(): int
    {
        return max(1, (int) $this->max_select);
    }
}
