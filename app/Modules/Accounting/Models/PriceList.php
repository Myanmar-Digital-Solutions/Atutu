<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Shared\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PriceList extends Model
{
    use BelongsToWorkspace;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ARCHIVED = 'archived';

    protected $table = 'price_lists';

    protected $fillable = [
        'name',
        'currency',
        'party_id',
        'starts_at',
        'ends_at',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'date',
            'ends_at' => 'date',
        ];
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'party_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PriceListItem::class, 'price_list_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function coversDate(\DateTimeInterface $date): bool
    {
        $day = $date->format('Y-m-d');

        return ($this->starts_at === null || $this->starts_at->format('Y-m-d') <= $day)
            && ($this->ends_at === null || $this->ends_at->format('Y-m-d') >= $day);
    }
}
