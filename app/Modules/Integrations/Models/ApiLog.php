<?php

namespace App\Modules\Integrations\Models;

use App\Modules\Suite\Support\BusinessSchema;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApiLog extends Model
{
    public const UPDATED_AT = null;

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'api_logs';

    protected $fillable = [
        'request_id',
        'method',
        'path',
        'route',
        'user_id',
        'workspace_id',
        'status_code',
        'duration_ms',
        'ip_address',
    ];

    protected function casts(): array
    {
        return [
            'status_code' => 'integer',
            'duration_ms' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
