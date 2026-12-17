<?php

namespace App\Modules\Integrations\Models;

use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IntegrationCredential extends Model
{
    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'integration_credentials';

    protected $fillable = [
        'kind',
        'secret',
        'expires_at',
        'rotated_at',
    ];

    protected function casts(): array
    {
        return [
            // Decrypted only when a driver places its call; never serialized out.
            'secret' => 'encrypted',
            'expires_at' => 'datetime',
            'rotated_at' => 'datetime',
        ];
    }

    public function integration(): BelongsTo
    {
        return $this->belongsTo(Integration::class, 'integration_id');
    }
}
