<?php

namespace App\Modules\Integrations\Webhooks\Models;

use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;

class WebhookDelivery extends Model
{
    protected $connection = BusinessSchema::CONNECTION;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'event',
        'url',
        'status',
        'attempts',
        'response_status',
        'error',
        'payload',
        'delivered_at',
        'endpoint_id',
        'workspace_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'delivered_at' => 'datetime',
            'attempts' => 'integer',
            'response_status' => 'integer',
        ];
    }
}
