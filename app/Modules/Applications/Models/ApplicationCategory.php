<?php

namespace App\Modules\Applications\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ApplicationCategory extends Model
{
    protected $table = 'application_categories';

    protected $fillable = [
        'slug',
        'name',
        'description',
        'icon',
        'color',
        'position',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function apps(): HasMany
    {
        return $this->hasMany(\App\Modules\MiniApps\Models\MiniApp::class, 'application_category_id');
    }
}
