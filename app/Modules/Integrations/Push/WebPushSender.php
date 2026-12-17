<?php

namespace App\Modules\Integrations\Push;

use App\Modules\Integrations\Push\Contracts\BrowserPushSender;
use App\Modules\Integrations\Push\Models\WebPushSubscription;
use GuzzleHttp\Client;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\ContentEncoding;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Psr\Http\Client\ClientInterface;

/**
 * Delivers to the web app's service worker, which is the only channel that
 * reaches a member whose browser tab is closed. An open tab hears the same fact
 * over the realtime socket, so the worker drops the banner when it sees one.
 */
class WebPushSender implements BrowserPushSender
{
    /** Push endpoints belong to the browser vendor, so a stalled one must not hold the queue. */
    private const TIMEOUT_SECONDS = 8;

    private const HIDDEN_BODY = 'Open Atutu to view details.';

    public function sendToUsers(array $userIds, string $title, ?string $body, array $data = []): void
    {
        $credentials = VapidKeys::credentials();

        if ($credentials === null || $userIds === []) {
            return;
        }

        $subscriptions = $this->deliverable($userIds);

        if ($subscriptions->isEmpty()) {
            return;
        }

        $push = new WebPush(
            ['VAPID' => $credentials],
            ['TTL' => 3600],
            $this->client(),
        );

        try {
            foreach ($subscriptions as $subscription) {
                $push->queueNotification(
                    new Subscription(
                        $subscription->endpoint,
                        $subscription->public_key,
                        $subscription->auth_token,
                        ContentEncoding::aes128gcm,
                    ),
                    (string) json_encode([
                        'notification' => [
                            'title' => mb_substr($title, 0, 120),
                            'body' => mb_substr($this->bodyFor($subscription, $body), 0, 140),
                        ],
                        'data' => $data,
                    ]),
                );
            }

            $this->record($push);
        } catch (\Throwable $exception) {
            Log::warning('Web push batch failed.', ['error' => $exception->getMessage()]);
        }
    }

    /**
     * Subscriptions of members who still want a push, capped per send so one
     * chatty conversation cannot occupy every worker slot.
     *
     * @param  list<int>  $userIds
     * @return Collection<int, WebPushSubscription>
     */
    private function deliverable(array $userIds): Collection
    {
        return WebPushSubscription::query()
            ->with('user:id,push_notifications,push_previews')
            ->whereIn('user_id', $userIds)
            ->whereHas('user', fn ($query) => $query->where('push_notifications', true))
            ->orderBy('id')
            ->limit(500)
            ->get()
            ->filter(fn (WebPushSubscription $subscription) => $subscription->user !== null);
    }

    private function bodyFor(WebPushSubscription $subscription, ?string $body): string
    {
        return $subscription->user->push_previews
            ? ($body ?? '')
            : self::HIDDEN_BODY;
    }

    /**
     * A push endpoint belongs to the browser vendor, so one that stalls must not
     * hold the queue worker. Split out because the wire format is only provable
     * against a recorded handler, never against a real vendor endpoint.
     */
    protected function client(): ClientInterface
    {
        return new Client(['timeout' => self::TIMEOUT_SECONDS, 'http_errors' => false]);
    }

    /**
     * A 404/410 means the browser threw the subscription away; keeping it would
     * spend a signed request on every future notification.
     */
    private function record(WebPush $push): void
    {
        $delivered = [];
        $expired = [];

        foreach ($push->flush() as $report) {
            if ($report->isSuccess()) {
                $delivered[] = $report->getEndpoint();

                continue;
            }

            if ($report->isSubscriptionExpired()) {
                $expired[] = $report->getEndpoint();

                continue;
            }

            Log::warning('Web push delivery failed.', [
                'status' => $report->getResponse()?->getStatusCode(),
                'reason' => $report->getReason(),
            ]);
        }

        if ($delivered !== []) {
            WebPushSubscription::query()->whereIn('endpoint', $delivered)->update(['last_sent_at' => now()]);
        }

        if ($expired !== []) {
            WebPushSubscription::query()->whereIn('endpoint', $expired)->delete();
        }
    }
}
