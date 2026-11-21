<?php

namespace App\Modules\PointBid\Services;

use App\Modules\PointBid\Models\PointBidAuditEvent;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;

class PointBidAuditService
{
    /**
     * Record an audit event without hidden prices. Admins resolve the price
     * from the encrypted ledger when they open the transaction.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function log(?User $actor, string $action, ?Model $subject = null, array $metadata = []): PointBidAuditEvent
    {
        return PointBidAuditEvent::query()->create([
            'actor_id' => $actor?->id,
            'action' => $action,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'metadata' => $metadata === [] ? null : $metadata,
            'created_at' => now(),
        ]);
    }
}
