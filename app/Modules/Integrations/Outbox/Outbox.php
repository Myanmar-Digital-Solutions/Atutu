<?php

namespace App\Modules\Integrations\Outbox;

use App\Modules\Integrations\Outbox\Models\OutboxEvent;
use Illuminate\Support\Collection;

/**
 * Durable, transactional outbox for outbound integration events.
 *
 * Recording participates in the ambient database transaction, so the intent to
 * emit an event commits (or rolls back) atomically with the business write that
 * produced it. A relay drains pending rows later; if the process or queue dies
 * after the commit but before delivery, the row survives and is recovered on
 * the next relay pass. Delivery is at-least-once.
 *
 * This class only persists state. Publishing is owned by the WebhookDispatcher
 * so the two never form a dependency cycle.
 */
class Outbox
{
    /**
     * Visibility lease: a claimed row is hidden from other relay passes for
     * this long. If a worker dies mid-publish, the lease expires and the row
     * becomes claimable again instead of being stuck in "publishing".
     */
    private const LEASE_SECONDS = 60;

    public function enabled(): bool
    {
        return (bool) config('atutu.outbox.enabled', false);
    }

    public function inline(): bool
    {
        return (bool) config('atutu.outbox.inline', true);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function record(string $event, array $payload): OutboxEvent
    {
        return OutboxEvent::query()->create([
            'event' => $event,
            'payload' => $payload,
            'status' => OutboxEvent::STATUS_PENDING,
            'attempts' => 0,
            'available_at' => null,
        ]);
    }

    /**
     * Atomically claim up to $limit due events (pending, or publishing rows
     * whose lease has expired). Each claim is a conditional update so two
     * concurrent relay passes never publish the same row twice.
     *
     * @return Collection<int, OutboxEvent>
     */
    public function claim(int $limit): Collection
    {
        $now = now();
        $lease = $now->copy()->addSeconds(self::LEASE_SECONDS);

        $ids = OutboxEvent::query()
            ->whereIn('status', [OutboxEvent::STATUS_PENDING, OutboxEvent::STATUS_PUBLISHING])
            ->where(fn ($query) => $query
                ->whereNull('available_at')
                ->orWhere('available_at', '<=', $now))
            ->oldest('id')
            ->limit(max(1, $limit))
            ->pluck('id');

        $claimed = new Collection;

        foreach ($ids as $id) {
            $affected = OutboxEvent::query()
                ->whereKey($id)
                ->whereIn('status', [OutboxEvent::STATUS_PENDING, OutboxEvent::STATUS_PUBLISHING])
                ->where(fn ($query) => $query
                    ->whereNull('available_at')
                    ->orWhere('available_at', '<=', $now))
                ->update([
                    'status' => OutboxEvent::STATUS_PUBLISHING,
                    'available_at' => $lease,
                ]);

            if ($affected === 1) {
                $event = OutboxEvent::query()->find($id);

                if ($event !== null) {
                    $claimed->push($event);
                }
            }
        }

        return $claimed;
    }

    public function markPublished(OutboxEvent $event): void
    {
        $event->forceFill([
            'status' => OutboxEvent::STATUS_PUBLISHED,
            'published_at' => now(),
            'available_at' => null,
            'last_error' => null,
        ])->save();
    }

    public function markFailed(OutboxEvent $event, string $error): void
    {
        $attempts = (int) $event->attempts + 1;
        $maxAttempts = max(1, (int) config('atutu.outbox.max_attempts', 5));
        $error = mb_substr($error, 0, 500);

        if ($attempts >= $maxAttempts) {
            $event->forceFill([
                'status' => OutboxEvent::STATUS_FAILED,
                'attempts' => $attempts,
                'last_error' => $error,
                'available_at' => null,
            ])->save();

            return;
        }

        $backoff = max(1, (int) config('atutu.outbox.backoff', 30));

        $event->forceFill([
            'status' => OutboxEvent::STATUS_PENDING,
            'attempts' => $attempts,
            'last_error' => $error,
            'available_at' => now()->addSeconds($backoff * $attempts),
        ])->save();
    }

    public function pendingCount(): int
    {
        return OutboxEvent::query()
            ->whereIn('status', [OutboxEvent::STATUS_PENDING, OutboxEvent::STATUS_PUBLISHING])
            ->count();
    }
}
