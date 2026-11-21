<?php

namespace App\Modules\Shared\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IdempotencyKey extends Model
{
    use Prunable;

    protected $table = 'idempotency_keys';

    protected $fillable = [
        'user_id',
        'scope',
        'key',
        'request_hash',
        'response_code',
        'response_body',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'response_code' => 'integer',
            'completed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isCompleted(): bool
    {
        return $this->completed_at !== null && $this->response_code !== null;
    }

    public function prunable(): Builder
    {
        $retentionDays = max(1, (int) config('atutu.idempotency.retention_days', 7));

        return static::query()->where(function (Builder $query) use ($retentionDays): void {
            $query->where('completed_at', '<=', now()->subDays($retentionDays))
                ->orWhere(function (Builder $query): void {
                    $query->whereNull('completed_at')
                        ->where('created_at', '<=', now()->subDay());
                });
        });
    }
}
