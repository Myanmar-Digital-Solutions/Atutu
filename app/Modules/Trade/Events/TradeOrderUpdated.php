<?php

namespace App\Modules\Trade\Events;

use App\Modules\Trade\Models\TradeOrder;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class TradeOrderUpdated implements ShouldBroadcastNow, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public TradeOrder $order) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        $channels = [];
        $seen = [];

        foreach ([$this->order->buyer_user_id, $this->order->seller_user_id] as $userId) {
            $userId = $userId === null ? 0 : (int) $userId;

            if ($userId > 0 && ! isset($seen[$userId])) {
                $seen[$userId] = true;
                $channels[] = new PrivateChannel('user.'.$userId);
            }
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'trade.order.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'event' => 'trade.order.updated',
            'order_id' => (int) $this->order->id,
            'number' => $this->order->number,
            'status' => $this->order->status,
            'payment_status' => $this->order->payment_status,
            'escrow_status' => $this->order->escrow_status,
            'updated_at' => optional($this->order->updated_at)->toIso8601String(),
        ];
    }
}
