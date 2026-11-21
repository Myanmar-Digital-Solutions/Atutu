<?php

namespace App\Modules\Subscriptions\Models;

use App\Modules\Shared\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

class UsageRecord extends Model
{
    use BelongsToWorkspace;

    protected $table = 'usage_records';

    protected $fillable = [
        'app',
        'key',
        'period_start',
        'period_end',
        'quantity',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
        ];
    }
}
