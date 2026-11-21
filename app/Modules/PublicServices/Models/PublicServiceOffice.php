<?php

namespace App\Modules\PublicServices\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PublicServiceOffice extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'slug',
        'name',
        'name_myanmar',
        'address',
        'township',
        'city',
        'phone',
        'opening_hours',
        'latitude',
        'longitude',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
        ];
    }

    public function services(): HasMany
    {
        return $this->hasMany(PublicService::class, 'office_id');
    }
}
