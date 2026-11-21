<?php

namespace App\Modules\Integrations\Webhooks\Jobs;

use App\Modules\Integrations\Webhooks\Models\WebhookDelivery;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class DeliverWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [10, 60];

    public function __construct(public int $deliveryId) {}

    public function handle(): void
    {
        $delivery = WebhookDelivery::query()->find($this->deliveryId);

        if ($delivery === null || $delivery->status === 'delivered') {
            return;
        }

        $body = (string) json_encode($delivery->payload, JSON_UNESCAPED_SLASHES);
        $signature = hash_hmac('sha256', $body, $this->secretFor($delivery));

        try {
            $response = Http::withHeaders([
                'X-Atutu-Event' => $delivery->event,
                'X-Atutu-Signature' => 'sha256='.$signature,
                'X-Atutu-Delivery' => (string) ($delivery->payload['id'] ?? $delivery->id),
                'X-Atutu-Attempt' => (string) $this->nextAttempt($delivery),
            ])
                ->withBody($body, 'application/json')
                ->connectTimeout(2)
                ->timeout(5)
                ->post($delivery->url);

            $delivery->forceFill([
                'status' => $response->successful() ? 'delivered' : 'failed',
                'attempts' => $this->nextAttempt($delivery),
                'response_status' => $response->status(),
                'error' => $response->successful()
                    ? null
                    : mb_substr('HTTP '.$response->status().' '.$response->body(), 0, 500),
                'delivered_at' => $response->successful() ? now() : null,
            ])->save();
        } catch (Throwable $exception) {
            $delivery->forceFill([
                'status' => 'failed',
                'attempts' => $this->nextAttempt($delivery),
                'error' => mb_substr($exception->getMessage(), 0, 500),
            ])->save();

            Log::warning('Webhook delivery failed.', [
                'delivery_id' => $delivery->id,
                'event' => $delivery->event,
                'url' => $delivery->url,
                'error' => $exception->getMessage(),
            ]);

            // Rethrowing lets the queue apply the configured backoff and
            // records terminal failures in failed_jobs for operators.
            throw $exception;
        }

        if ($delivery->status !== 'delivered') {
            throw new RuntimeException(
                'Webhook '.$delivery->url.' answered HTTP '.(string) $delivery->response_status
            );
        }
    }

    public function failed(Throwable $exception): void
    {
        WebhookDelivery::query()
            ->whereKey($this->deliveryId)
            ->update([
                'status' => 'failed',
                'error' => mb_substr($exception->getMessage(), 0, 500),
            ]);
    }

    private function nextAttempt(WebhookDelivery $delivery): int
    {
        return max(1, (int) $delivery->attempts + 1, $this->attempts());
    }

    private function secretFor(WebhookDelivery $delivery): string
    {
        foreach ((array) config('services.webhooks.endpoints', []) as $endpoint) {
            if (is_array($endpoint) && ($endpoint['url'] ?? null) === $delivery->url) {
                return (string) ($endpoint['secret'] ?? '');
            }
        }

        return '';
    }
}
