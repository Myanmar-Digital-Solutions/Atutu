<?php

namespace App\Modules\Applications\Models;

use Illuminate\Database\Eloquent\Model;

class ApplicationModule extends Model
{
    protected $table = 'application_modules';

    protected $fillable = [
        'app',
        'key',
        'name',
        'description',
        'is_core',
        'position',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_core' => 'boolean',
            'is_active' => 'boolean',
        ];
    }
}
