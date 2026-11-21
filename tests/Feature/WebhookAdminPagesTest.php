<?php

namespace Tests\Feature;

use App\Modules\Integrations\Webhooks\Models\WebhookDelivery;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WebhookAdminPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_webhook_tabs_render_with_delivery_data(): void
    {
        $admin = User::factory()->admin()->create();

        config([
            'services.webhooks.endpoints' => [
                [
                    'url' => 'https://hooks.example.test/orders',
                    'secret' => 'top-secret',
                    'events' => ['order.paid'],
                ],
                [
                    'url' => 'https://hooks.example.test/all',
                    'secret' => 'another-secret',
                ],
            ],
        ]);

        WebhookDelivery::query()->create([
            'event' => 'order.paid',
            'url' => 'https://hooks.example.test/orders',
            'status' => 'delivered',
            'attempts' => 1,
            'response_status' => 200,
            'payload' => ['id' => '01HQDELIVERED', 'event' => 'order.paid'],
            'delivered_at' => now(),
        ]);

        WebhookDelivery::query()->create([
            'event' => 'order.paid',
            'url' => 'https://hooks.example.test/orders',
            'status' => 'failed',
            'attempts' => 3,
            'error' => 'Connection refused',
            'payload' => ['id' => '01HQFAILED', 'event' => 'order.paid'],
        ]);

        WebhookDelivery::query()->create([
            'event' => 'message.created',
            'url' => 'https://hooks.example.test/all',
            'status' => 'pending',
            'attempts' => 0,
            'payload' => ['id' => '01HQPENDING', 'event' => 'message.created'],
        ]);

        WebhookDelivery::query()->create([
            'event' => 'message.created',
            'url' => 'https://retired.example.test/hook',
            'status' => 'delivered',
            'attempts' => 1,
            'response_status' => 204,
            'payload' => ['id' => '01HQRETIRED', 'event' => 'message.created'],
        ]);

        $this->actingAs($admin);

        $this->get(route('admin.webhooks.index'))
            ->assertOk()
            ->assertSee('Failed &amp; retries', false)
            ->assertSee('https://hooks.example.test/orders')
            ->assertSee('Connection refused');

        $this->get(route('admin.webhooks.deliveries'))
            ->assertOk()
            ->assertSee('message.created')
            ->assertSee('https://hooks.example.test/all');

        $this->get(route('admin.webhooks.failed'))
            ->assertOk()
            ->assertSee('Connection refused')
            ->assertSee('Retry now');

        $this->get(route('admin.webhooks.endpoints'))
            ->assertOk()
            ->assertSee('https://hooks.example.test/orders')
            ->assertSee('https://retired.example.test/hook')
            ->assertSee('order.paid')
            ->assertSee('All events');

        $this->get(route('admin.webhooks.events'))
            ->assertOk()
            ->assertSee('order.paid')
            ->assertSee('message.created')
            ->assertSee('50%');

        $delivery = WebhookDelivery::query()->where('status', 'failed')->firstOrFail();

        $this->get(route('admin.webhooks.show', $delivery))
            ->assertOk()
            ->assertSee('Failed &amp; retries', false);
    }
}
