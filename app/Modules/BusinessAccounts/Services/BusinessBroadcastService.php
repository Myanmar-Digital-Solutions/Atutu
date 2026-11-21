<?php

namespace App\Modules\BusinessAccounts\Services;

use App\Modules\BusinessAccounts\Models\BusinessBroadcast;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\OrderItem;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Throwable;

class BusinessBroadcastService
{
    public function __construct(
        private readonly BusinessAccountService $accounts,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * @return list<array{key: string, label: string, count: int}>
     */
    public function segments(Vendor $vendor): array
    {
        $recentDays = max(1, (int) config('atutu.business_accounts.broadcast_recent_days', 30));
        $topLimit = max(1, (int) config('atutu.business_accounts.broadcast_top_buyers', 100));

        $base = Order::query()
            ->whereNotIn('status', [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED])
            ->whereHas('items', fn ($query) => $query->where('vendor_id', $vendor->id));

        $customers = (int) (clone $base)->distinct()->count('user_id');
        $recent = (int) (clone $base)
            ->where('created_at', '>=', now()->subDays($recentDays))
            ->distinct()
            ->count('user_id');

        return [
            [
                'key' => BusinessBroadcast::AUDIENCE_CUSTOMERS,
                'label' => 'All customers',
                'count' => $customers,
            ],
            [
                'key' => BusinessBroadcast::AUDIENCE_RECENT_BUYERS,
                'label' => 'Recent buyers ('.$recentDays.' days)',
                'count' => $recent,
            ],
            [
                'key' => BusinessBroadcast::AUDIENCE_TOP_BUYERS,
                'label' => 'Top '.$topLimit.' buyers',
                'count' => min($topLimit, $customers),
            ],
        ];
    }

    /**
     * @return Collection<int, int>
     */
    public function recipientIds(Vendor $vendor, string $audience, ?int $excludeUserId = null): Collection
    {
        $limit = max(1, (int) config('atutu.business_accounts.broadcast_recipient_limit', 1000));

        $query = Order::query()
            ->whereNotIn('status', [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED])
            ->whereHas('items', fn ($builder) => $builder->where('vendor_id', $vendor->id));

        $ids = match ($audience) {
            BusinessBroadcast::AUDIENCE_RECENT_BUYERS => (clone $query)
                ->where('created_at', '>=', now()->subDays(
                    max(1, (int) config('atutu.business_accounts.broadcast_recent_days', 30)),
                ))
                ->distinct()
                ->limit($limit)
                ->pluck('user_id'),
            BusinessBroadcast::AUDIENCE_TOP_BUYERS => OrderItem::query()
                ->join('orders', 'orders.id', '=', 'order_items.order_id')
                ->where('order_items.vendor_id', $vendor->id)
                ->whereNotIn('orders.status', [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED])
                ->groupBy('orders.user_id')
                ->orderByDesc('spend')
                ->limit(min($limit, max(1, (int) config('atutu.business_accounts.broadcast_top_buyers', 100))))
                ->selectRaw('orders.user_id, SUM(order_items.line_total) as spend')
                ->pluck('orders.user_id'),
            default => (clone $query)->distinct()->limit($limit)->pluck('user_id'),
        };

        return $ids
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0 && $id !== $excludeUserId)
            ->unique()
            ->values();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $user, Vendor $vendor, array $data): BusinessBroadcast
    {
        $audience = $this->audience($data['audience'] ?? null);
        $draft = (bool) ($data['draft'] ?? false);
        $scheduledFor = $this->scheduleAt($data['scheduled_for'] ?? null);

        if (! $draft) {
            $this->assertQuota($vendor);
        }

        $recipients = $this->recipientIds($vendor, $audience, $user->id);

        $broadcast = BusinessBroadcast::query()->create([
            'vendor_id' => $vendor->id,
            'user_id' => $user->id,
            'title' => mb_substr(trim((string) $data['title']), 0, 160),
            'body' => mb_substr(trim((string) $data['body']), 0, 500),
            'audience' => $audience,
            'status' => BusinessBroadcast::STATUS_DRAFT,
            'filters' => $data['filters'] ?? null,
            'audience_count' => $recipients->count(),
            'sent_count' => 0,
            'scheduled_for' => $draft ? null : $scheduledFor,
        ]);

        if ($draft) {
            return $broadcast->refresh();
        }

        if ($scheduledFor !== null) {
            $broadcast->forceFill(['status' => BusinessBroadcast::STATUS_SCHEDULED])->save();

            return $broadcast->refresh();
        }

        return $this->dispatch($broadcast);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Vendor $vendor, BusinessBroadcast $broadcast, array $data): BusinessBroadcast
    {
        $this->authorize($vendor, $broadcast);

        if (! $broadcast->isEditable()) {
            throw ValidationException::withMessages([
                'broadcast' => ['Only drafts and scheduled broadcasts can be edited.'],
            ]);
        }

        $audience = $this->audience($data['audience'] ?? $broadcast->audience);
        $sendNow = (bool) ($data['send_now'] ?? false);

        $scheduledFor = array_key_exists('scheduled_for', $data)
            ? $this->scheduleAt($data['scheduled_for'])
            : ($broadcast->isScheduled() ? $broadcast->scheduled_for : null);

        $wasDraft = $broadcast->isDraft();

        if ($wasDraft && ($sendNow || $scheduledFor !== null)) {
            $this->assertQuota($vendor);
        }

        $recipients = $this->recipientIds($vendor, $audience, $broadcast->user_id);

        $broadcast->fill([
            'title' => mb_substr(trim((string) ($data['title'] ?? $broadcast->title)), 0, 160),
            'body' => mb_substr(trim((string) ($data['body'] ?? $broadcast->body)), 0, 500),
            'audience' => $audience,
            'filters' => $data['filters'] ?? $broadcast->filters,
            'audience_count' => $recipients->count(),
            'scheduled_for' => $scheduledFor,
        ]);

        $broadcast->status = $sendNow || $scheduledFor === null
            ? BusinessBroadcast::STATUS_DRAFT
            : BusinessBroadcast::STATUS_SCHEDULED;

        $broadcast->save();

        if ($sendNow) {
            return $this->dispatch($broadcast);
        }

        return $broadcast->refresh();
    }

    public function send(Vendor $vendor, BusinessBroadcast $broadcast): BusinessBroadcast
    {
        $this->authorize($vendor, $broadcast);

        if (! $broadcast->isDraft() && ! $broadcast->isScheduled()) {
            throw ValidationException::withMessages([
                'broadcast' => ['This broadcast has already been sent or cancelled.'],
            ]);
        }

        if ($broadcast->isDraft()) {
            $this->assertQuota($vendor);
        }

        return $this->dispatch($broadcast);
    }

    public function cancel(Vendor $vendor, BusinessBroadcast $broadcast): BusinessBroadcast
    {
        $this->authorize($vendor, $broadcast);

        if (! $broadcast->isEditable()) {
            throw ValidationException::withMessages([
                'broadcast' => ['Only drafts and scheduled broadcasts can be cancelled.'],
            ]);
        }

        $broadcast->forceFill([
            'status' => BusinessBroadcast::STATUS_CANCELLED,
            'cancelled_at' => now(),
        ])->save();

        return $broadcast->refresh();
    }

    public function dispatch(BusinessBroadcast $broadcast): BusinessBroadcast
    {
        try {
            $recipients = $this->recipientIds(
                $broadcast->vendor,
                $broadcast->audience,
                $broadcast->user_id,
            );

            $sentCount = $this->notifications->notifyMany(
                $recipients,
                'business.broadcast',
                $broadcast->vendor->name.': '.$broadcast->title,
                $broadcast->body,
                [
                    'vendor_id' => $broadcast->vendor_id,
                    'business_broadcast_id' => $broadcast->id,
                ],
            );

            $broadcast->forceFill([
                'status' => BusinessBroadcast::STATUS_SENT,
                'audience_count' => $recipients->count(),
                'sent_count' => $sentCount,
                'sent_at' => now(),
                'failure_reason' => null,
            ])->save();
        } catch (Throwable $exception) {
            $broadcast->forceFill([
                'status' => BusinessBroadcast::STATUS_FAILED,
                'failure_reason' => mb_substr($exception->getMessage(), 0, 255),
            ])->save();
        }

        return $broadcast->refresh();
    }

    /**
     * @return array{sent: int, failed: int}
     */
    public function dispatchDue(int $limit = 25): array
    {
        $limit = max(1, min(200, $limit));

        $due = BusinessBroadcast::query()
            ->due()
            ->orderBy('scheduled_for')
            ->limit($limit)
            ->get();

        $sent = 0;
        $failed = 0;

        foreach ($due as $broadcast) {
            $broadcast = $this->dispatch($broadcast);

            if ($broadcast->status === BusinessBroadcast::STATUS_SENT) {
                $sent++;
            } else {
                $failed++;
            }
        }

        return ['sent' => $sent, 'failed' => $failed];
    }

    private function assertQuota(Vendor $vendor): void
    {
        $entitlements = $this->accounts->entitlements($vendor);
        $limit = $entitlements['broadcast_monthly_limit'];
        $used = $this->accounts->broadcastsThisMonth($vendor)
            + $this->accounts->scheduledBroadcasts($vendor);

        if ($limit <= 0) {
            throw ValidationException::withMessages([
                'plan' => ['Broadcasts are not included in your current plan. Upgrade to unlock them.'],
            ]);
        }

        if ($used >= $limit) {
            throw ValidationException::withMessages([
                'plan' => ['You have used all '.$limit.' broadcasts this month.'],
            ]);
        }
    }

    private function authorize(Vendor $vendor, BusinessBroadcast $broadcast): void
    {
        abort_unless($broadcast->vendor_id === $vendor->id, 404);
    }

    private function audience(?string $audience): string
    {
        $audience = $audience === null || trim($audience) === ''
            ? BusinessBroadcast::AUDIENCE_CUSTOMERS
            : (string) $audience;

        if (! in_array($audience, BusinessBroadcast::AUDIENCES, true)) {
            throw ValidationException::withMessages([
                'audience' => ['Choose a valid audience.'],
            ]);
        }

        return $audience;
    }

    private function scheduleAt(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            $at = $value instanceof Carbon ? $value->copy() : Carbon::parse((string) $value);
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'scheduled_for' => ['Choose a valid send time.'],
            ]);
        }

        $ahead = max(1, (int) config('atutu.business_accounts.broadcast_schedule_ahead_days', 60));

        if ($at->isPast()) {
            throw ValidationException::withMessages([
                'scheduled_for' => ['Choose a future time, or send it now.'],
            ]);
        }

        if ($at->gt(now()->addDays($ahead))) {
            throw ValidationException::withMessages([
                'scheduled_for' => ['Broadcasts can be scheduled up to '.$ahead.' days ahead.'],
            ]);
        }

        return $at;
    }
}
