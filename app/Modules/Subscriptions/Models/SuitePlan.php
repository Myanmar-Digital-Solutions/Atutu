<?php

namespace App\Modules\Subscriptions\Models;

use App\Modules\Shared\Models\Concerns\KeepsPlatformConnection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SuitePlan extends Model
{
    use KeepsPlatformConnection;

    public const PERIOD_MONTHLY = 'monthly';

    public const PERIOD_QUARTERLY = 'quarterly';

    public const PERIOD_YEARLY = 'yearly';

    protected $table = 'suite_plans';

    protected $fillable = [
        'name',
        'slug',
        'description',
        'price',
        'currency',
        'billing_period',
        'seat_limit',
        'is_public',
        'position',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'seat_limit' => 'integer',
            'is_public' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function features(): HasMany
    {
        return $this->hasMany(SuitePlanFeature::class, 'plan_id');
    }

    public function featureValue(string $app, string $key): ?int
    {
        return $this->features->first(
            fn (SuitePlanFeature $feature) => $feature->app === $app && $feature->key === $key,
        )?->value_numeric;
    }
}
