<?php

namespace App\Modules\Bills\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BillProvider extends Model
{
    public const CATEGORY_MOBILE = 'mobile';

    public const CATEGORY_INTERNET = 'internet';

    public const CATEGORY_ELECTRICITY = 'electricity';

    public const CATEGORY_WATER = 'water';

    /**
     * @var array<string, array{label: string, icon: string, description: string}>
     */
    public const CATEGORIES = [
        self::CATEGORY_MOBILE => [
            'label' => 'Mobile top-up',
            'icon' => 'smartphone',
            'description' => 'Top up any Myanmar mobile number or buy a data package.',
        ],
        self::CATEGORY_INTERNET => [
            'label' => 'Internet bills',
            'icon' => 'wifi',
            'description' => 'Pay monthly home fibre and wireless internet bills.',
        ],
        self::CATEGORY_ELECTRICITY => [
            'label' => 'Electricity',
            'icon' => 'bolt',
            'description' => 'Pay your YESC or MESC electricity bill.',
        ],
        self::CATEGORY_WATER => [
            'label' => 'Water',
            'icon' => 'droplet',
            'description' => 'Pay your YCDC or MCDC water bill.',
        ],
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'slug',
        'name',
        'category',
        'description',
        'icon',
        'color',
        'account_label',
        'account_hint',
        'is_active',
        'sort_order',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function products(): HasMany
    {
        return $this->hasMany(BillProduct::class);
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(BillAccount::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(BillPayment::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function isMobile(): bool
    {
        return $this->category === self::CATEGORY_MOBILE;
    }

    /**
     * Internet, electricity and water are looked up from the biller before
     * payment; mobile services are bought straight from a product or amount.
     */
    public function isUtility(): bool
    {
        return in_array($this->category, [
            self::CATEGORY_INTERNET,
            self::CATEGORY_ELECTRICITY,
            self::CATEGORY_WATER,
        ], true);
    }

    /**
     * @return array{label: string, icon: string, description: string}
     */
    public function categoryMeta(): array
    {
        return self::CATEGORIES[$this->category] ?? [
            'label' => ucfirst($this->category),
            'icon' => 'receipt',
            'description' => '',
        ];
    }
}
