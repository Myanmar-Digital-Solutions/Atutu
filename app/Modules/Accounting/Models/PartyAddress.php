<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Shared\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PartyAddress extends Model
{
    use BelongsToWorkspace;

    public const KIND_BILLING = 'billing';

    public const KIND_SHIPPING = 'shipping';

    public const KIND_REGISTERED = 'registered';

    public const KIND_OTHER = 'other';

    protected $table = 'party_addresses';

    protected $fillable = [
        'party_id',
        'kind',
        'line1',
        'line2',
        'city',
        'region',
        'postal_code',
        'country_code',
        'is_default',
    ];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
        ];
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'party_id');
    }

    public function scopeDefault(Builder $query): Builder
    {
        return $query->where('is_default', true);
    }
}
