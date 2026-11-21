<?php

namespace App\Modules\Subscriptions\Models;

use App\Modules\Payments\Models\Payment;
use App\Modules\Shared\Models\Concerns\BelongsToWorkspace;
use App\Modules\Suite\Models\SuiteWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SuiteSubscription extends Model
{
    use BelongsToWorkspace;

    public const STATUS_TRIALING = 'trialing';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_PAST_DUE = 'past_due';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_EXPIRED = 'expired';

    protected $table = 'suite_subscriptions';

    protected $fillable = [
        'suite_plan_id',
        'status',
        'current_period_start',
        'current_period_end',
        'trial_ends_at',
        'cancelled_at',
        'payment_id',
        'price_paid',
        'currency',
    ];

    protected function casts(): array
    {
        return [
            'price_paid' => 'integer',
            'current_period_start' => 'datetime',
            'current_period_end' => 'datetime',
            'trial_ends_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SuitePlan::class, 'suite_plan_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SuiteSubscriptionItem::class, 'subscription_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', [self::STATUS_ACTIVE, self::STATUS_TRIALING, self::STATUS_PAST_DUE]);
    }

    public function covers(string $app): bool
    {
        $addon = $this->items->contains(
            fn (SuiteSubscriptionItem $item) => $item->kind === 'addon_app' && $item->app === $app,
        );

        if ($addon || $this->plan === null) {
            return $addon;
        }

        // Any feature the plan carries for an app implies the app itself is
        // included; a plan does not constrain software it does not sell.
        return $this->plan->features->contains(fn ($feature) => $feature->app === $app);
    }
}
