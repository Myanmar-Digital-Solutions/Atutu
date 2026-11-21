<?php

namespace App\Modules\Workflow\Models;

use App\Modules\Shared\Models\Concerns\BelongsToWorkspace;
use App\Modules\Suite\Models\SuiteWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WebhookEndpoint extends Model
{
    use BelongsToWorkspace;

    protected $table = 'webhook_endpoints';

    protected $fillable = [
        'name',
        'url',
        'secret_hash',
        'events',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'events' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(\App\Modules\Integrations\Webhooks\Models\WebhookDelivery::class, 'endpoint_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function listensTo(string $event): bool
    {
        $events = $this->events ?? ['*'];

        return $events === ['*'] || in_array($event, $events, true);
    }
}
