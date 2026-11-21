<?php

namespace App\Modules\Delivery\Models;

use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CourierPartner extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUS_REJECTED = 'rejected';

    /**
     * @var array<string, string>
     */
    public const STATUSES = [
        self::STATUS_PENDING => 'Pending review',
        self::STATUS_ACTIVE => 'Active',
        self::STATUS_SUSPENDED => 'Suspended',
        self::STATUS_REJECTED => 'Rejected',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'vendor_id',
        'name',
        'tagline',
        'phone',
        'color',
        'base_fee',
        'per_kg',
        'per_km',
        'status',
        'review_note',
        'reviewed_by',
        'reviewed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'base_fee' => 'integer',
            'per_kg' => 'integer',
            'per_km' => 'integer',
            'reviewed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query
            ->where('status', self::STATUS_ACTIVE)
            ->whereHas('vendor', fn (Builder $vendor): Builder => $vendor->where('status', Vendor::STATUS_ACTIVE));
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE
            && $this->vendor !== null
            && $this->vendor->isActive();
    }

    public function displayKey(): string
    {
        return 'partner-'.$this->id;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst($this->status);
    }
}
