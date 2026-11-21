<?php

namespace Tests\Feature;

use App\Modules\Payments\Drivers\WavePaymentGateway;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SandboxModeTest extends TestCase
{
    use RefreshDatabase;

    private function enableWave(string $baseUrl, ?string $mode = null): void
    {
        config([
            'atutu.payments.hosted.wave.enabled' => true,
            'atutu.payments.hosted.wave.base_url' => $baseUrl,
            'atutu.payments.hosted.wave.mode' => $mode,
            'atutu.payments.hosted.wave.auth_url' => null,
            'atutu.payments.hosted.wave.merchant_id' => 'wave-merchant',
            'atutu.payments.hosted.wave.secret' => 'sandbox-secret',
            'atutu.payments.hosted.wave.merchant_name' => 'Atutu',
            'atutu.payments.hosted.wave.frontend_result_url' => 'https://staging.example.com/wallet',
            'atutu.payments.hosted.wave.backend_result_url' => 'https://staging.example.com/api/v1/webhooks/wave',
            'atutu.payments.hosted.wave.time_to_live' => 600,
        ]);
    }

    public function test_mode_is_derived_from_the_base_url(): void
    {
        $this->enableWave('https://testpayments.wavemoney.io:8107');
        $this->assertSame('sandbox', (new WavePaymentGateway)->mode());

        $this->enableWave('https://payments.wavemoney.io');
        $this->assertSame('live', (new WavePaymentGateway)->mode());
    }

    public function test_explicit_mode_overrides_the_base_url(): void
    {
        $this->enableWave('https://testpayments.wavemoney.io:8107', 'live');
        $this->assertSame('live', (new WavePaymentGateway)->mode());

        $this->enableWave('https://payments.wavemoney.io', 'sandbox');
        $this->assertSame('sandbox', (new WavePaymentGateway)->mode());
    }

    public function test_wave_top_up_response_advertises_sandbox_mode(): void
    {
        $this->enableWave('https://testpayments.wavemoney.io:8107');

        Http::fake([
            'https://testpayments.wavemoney.io:8107/payment' => Http::response([
                'message' => 'success',
                'transaction_id' => 'TX-SANDBOX',
            ]),
        ]);

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/wallet/topups/wave', ['amount' => 5000])
            ->assertStatus(202)
            ->assertJsonPath('data.mode', 'sandbox')
            ->assertJsonPath('data.pending', true);
    }

    public function test_admin_payments_panel_shows_the_sandbox_banner(): void
    {
        $this->enableWave('https://testpayments.wavemoney.io:8107');

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $this->get(route('admin.payments.index'))
            ->assertOk()
            ->assertSee('sandbox', false);
    }
}
