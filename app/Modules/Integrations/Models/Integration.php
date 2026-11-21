<?php

namespace App\Modules\Integrations\Models;

use App\Modules\Shared\Models\Concerns\BelongsToWorkspace;
use App\Modules\Suite\Models\SuiteMember;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Integration extends Model
{
    use BelongsToWorkspace;

    public const STATUS_CONNECTED = 'connected';

    public const STATUS_DISCONNECTED = 'disconnected';

    public const STATUS_ERROR = 'error';

    protected $table = 'integrations';

    protected $fillable = [
        'provider',
        'name',
        'status',
        'config',
        'last_synced_at',
        'connected_by_member_id',
    ];

    protected function casts(): array
    {
        return [
            // Non-secret configuration only; secrets live in integration_credentials.
            'config' => 'array',
            'last_synced_at' => 'datetime',
        ];
    }

    public function credentials(): HasMany
    {
        return $this->hasMany(IntegrationCredential::class, 'integration_id');
    }

    public function connectedBy(): BelongsTo
    {
        return $this->belongsTo(SuiteMember::class, 'connected_by_member_id');
    }
}
