<?php

namespace App\Modules\HireMe\Events;

use App\Modules\HireMe\Models\HireInvoice;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class HireInvoiceUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public HireInvoice $invoice,
        public string $eventType,
        public array $extra = [],
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('hire.request.'.$this->invoice->service_request_id),
            new PrivateChannel('user.'.$this->invoice->customer_id),
            new PrivateChannel('user.'.$this->invoice->professional_id),
        ];
    }

    public function broadcastAs(): string
    {
        return 'hire.invoice.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'event' => 'hire.invoice.updated',
            'type' => $this->eventType,
            'request_id' => $this->invoice->service_request_id,
            'invoice_id' => $this->invoice->id,
            'status' => $this->invoice->status,
            'channel' => $this->invoice->payment_channel,
            'amount' => $this->invoice->total,
            ...$this->extra,
        ];
    }
}
