<?php

namespace App\Modules\Trade\Services;

use App\Modules\Trade\Models\TradeAuditEvent;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

class TradeAuditService
{
    /**
     * Append a hash-chained event. Each subject owns its own chain so a busy
     * order never blocks an unrelated organization's audit writes.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function record(
        Model $subject,
        string $action,
        ?User $actor = null,
        ?int $organizationId = null,
        ?string $fromStatus = null,
        ?string $toStatus = null,
        ?string $reason = null,
        array $metadata = [],
    ): TradeAuditEvent {
        $type = $subject->getMorphClass();
        $id = (int) $subject->getKey();

        $previous = TradeAuditEvent::query()
            ->where('subject_type', $type)
            ->where('subject_id', $id)
            ->latest('id')
            ->value('hash');

        $createdAt = now();

        $payload = json_encode([
            'subject_type' => $type,
            'subject_id' => $id,
            'action' => $action,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'actor_id' => $actor?->id,
            'organization_id' => $organizationId,
            'reason' => $reason,
            'metadata' => Arr::sortRecursive($metadata),
            'created_at' => $createdAt->toIso8601String(),
        ], JSON_THROW_ON_ERROR);

        return TradeAuditEvent::query()->create([
            'subject_type' => $type,
            'subject_id' => $id,
            'organization_id' => $organizationId,
            'actor_user_id' => $actor?->id,
            'actor_role' => $this->actorRole($actor, $organizationId),
            'action' => $action,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'reason' => $reason,
            'metadata' => $metadata === [] ? null : $metadata,
            'ip_address' => request()?->ip(),
            'user_agent' => mb_substr((string) request()?->userAgent(), 0, 255),
            'previous_hash' => $previous,
            'hash' => hash('sha256', ($previous ?? '').'|'.$payload),
            'created_at' => $createdAt,
        ]);
    }

    private function actorRole(?User $actor, ?int $organizationId): ?string
    {
        if ($actor === null) {
            return null;
        }

        if ($organizationId === null) {
            return $actor->isAdmin() ? 'admin' : null;
        }

        return app(TradeAccessService::class)->memberForOrg($actor, $organizationId)?->role;
    }
}
