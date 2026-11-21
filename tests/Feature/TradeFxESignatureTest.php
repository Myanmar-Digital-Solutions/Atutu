<?php

namespace Tests\Feature;

use App\Modules\Trade\Models\TradeContract;
use App\Modules\Trade\Models\TradeFxRate;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeOrganizationMember;
use App\Modules\Trade\Models\TradeSignatureRequest;
use App\Modules\Trade\Services\FxService;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TradeFxESignatureTest extends TestCase
{
    use RefreshDatabase;

    private function organization(User $owner, array $attributes = []): TradeOrganization
    {
        $organization = TradeOrganization::query()->create(array_merge([
            'kind' => TradeOrganization::KIND_COMPANY,
            'name' => 'Org '.uniqid(),
            'slug' => 'org-'.uniqid(),
            'country_code' => 'MM',
            'verification_status' => TradeOrganization::VERIFICATION_VERIFIED,
            'verified_at' => now(),
            'verification_expires_at' => now()->addYear(),
            'tier' => TradeOrganization::TIER_VERIFIED,
            'status' => TradeOrganization::STATUS_ACTIVE,
            'created_by' => $owner->id,
        ], $attributes));

        $organization->members()->create([
            'user_id' => $owner->id,
            'role' => TradeOrganizationMember::ROLE_OWNER,
            'status' => TradeOrganizationMember::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        return $organization;
    }

    private function contract(TradeOrganization $buyer, TradeOrganization $seller, User $creator): TradeContract
    {
        return TradeContract::query()->create([
            'number' => 'TC-'.uniqid(),
            'type' => TradeContract::TYPE_SALES,
            'status' => TradeContract::STATUS_PENDING_SIGNATURE,
            'buyer_org_id' => $buyer->id,
            'seller_org_id' => $seller->id,
            'currency' => 'ATT',
            'currency_exponent' => 0,
            'value' => 2500000,
            'created_by' => $creator->id,
        ]);
    }

    public function test_fx_conversion_uses_inverse_pairs_and_guards_spreads(): void
    {
        $admin = User::factory()->admin()->create();
        $fx = app(FxService::class);

        $fx->upsert($admin, [
            'base_currency' => 'USD',
            'quote_currency' => 'ATT',
            'rate' => 3500,
        ]);

        $converted = $fx->convert(10000, 'USD', 'ATT');
        $this->assertSame(350000, $converted['amount']);
        $this->assertSame(1.0, $fx->rate('USD', 'USD'));

        $inverse = $fx->convert(350000, 'ATT', 'USD');
        $this->assertSame(10000, $inverse['amount']);

        $this->assertNull($fx->convert(1000, 'GBP', 'ATT'));

        try {
            $fx->upsert($admin, [
                'base_currency' => 'ATT',
                'quote_currency' => 'USD',
                'rate' => 0.0004,
            ]);
            $this->fail('Expected the spread guard to reject the rate.');
        } catch (ValidationException) {
            $this->assertDatabaseMissing('trade_fx_rates', ['base_currency' => 'ATT', 'quote_currency' => 'USD']);
        }

        $this->assertSame(1, TradeFxRate::query()->active()->count());
    }

    public function test_fx_api_returns_rates_and_converts_amounts(): void
    {
        $user = User::factory()->create();
        $this->organization($user);
        $admin = User::factory()->admin()->create();

        app(FxService::class)->upsert($admin, [
            'base_currency' => 'USD',
            'quote_currency' => 'ATT',
            'rate' => 3500,
            'source' => 'cbm',
        ]);

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/trade/fx/rates?base=USD')
            ->assertOk()
            ->assertJsonPath('data.0.base_currency', 'USD')
            ->assertJsonPath('data.0.quote_currency', 'ATT');

        $this->getJson('/api/v1/trade/fx/convert?amount=10000&from=USD&to=ATT')
            ->assertOk()
            ->assertJsonPath('data.amount', 350000)
            ->assertJsonPath('data.from', 'USD');

        $this->getJson('/api/v1/trade/fx/convert?amount=1000&from=GBP&to=ATT')
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'fx_rate_missing');
    }

    public function test_esign_request_and_signed_callback_activate_the_contract(): void
    {
        config()->set('atutu.trades.esign.webhook_secret', 'test-secret');

        $buyerUser = User::factory()->create();
        $sellerUser = User::factory()->create();
        $buyer = $this->organization($buyerUser);
        $seller = $this->organization($sellerUser);
        $contract = $this->contract($buyer, $seller, $buyerUser);

        Sanctum::actingAs($buyerUser);

        $request = $this->postJson('/api/v1/trade/contracts/'.$contract->id.'/esign', [
            'provider' => 'internal',
        ])->assertCreated();

        $reference = $request->json('data.provider_reference');
        $this->assertSame(TradeSignatureRequest::STATUS_SENT, $request->json('data.status'));
        $this->assertNotEmpty($request->json('data.document_hash'));

        $this->postJson('/api/v1/trade/contracts/'.$contract->id.'/esign', ['provider' => 'internal'])
            ->assertCreated()
            ->assertJsonPath('data.provider_reference', $reference);

        $this->assertDatabaseCount('trade_signature_requests', 1);

        $this->postJson('/api/v1/trade/esign/callback', ['provider_reference' => $reference, 'status' => 'signed'], [
            'X-Trade-Signature' => 'bad-signature',
        ])->assertForbidden();

        $this->signedCallback(['provider_reference' => $reference, 'status' => 'signed', 'signer_name' => 'Buyer Boss'])
            ->assertOk()
            ->assertJsonPath('data.status', TradeSignatureRequest::STATUS_SIGNED);

        $this->assertNotNull($contract->refresh()->buyer_signed_at);
        $this->assertSame(TradeContract::STATUS_PENDING_SIGNATURE, $contract->status);

        Sanctum::actingAs($sellerUser);

        $sellerRequest = $this->postJson('/api/v1/trade/contracts/'.$contract->id.'/esign', [
            'provider' => 'internal',
        ])->assertCreated();

        $this->signedCallback([
            'provider_reference' => $sellerRequest->json('data.provider_reference'),
            'status' => 'signed',
            'signer_name' => 'Seller Boss',
        ])->assertOk();

        $contract->refresh();
        $this->assertSame(TradeContract::STATUS_ACTIVE, $contract->status);
        $this->assertNotNull($contract->signature_hash);
        $this->assertSame('Seller Boss', $contract->seller_signer_name);

        $this->signedCallback(['provider_reference' => $reference, 'status' => 'signed'])->assertOk();
        $this->assertSame(TradeContract::STATUS_ACTIVE, $contract->refresh()->status);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_esign_callback_is_rejected_when_the_secret_is_not_configured(): void
    {
        config()->set('atutu.trades.esign.webhook_secret', null);

        $payload = ['provider_reference' => 'ESG-X', 'status' => 'signed'];

        $this->postJson('/api/v1/trade/esign/callback', $payload, [
            'X-Trade-Signature' => hash_hmac('sha256', json_encode($payload), 'anything'),
        ])->assertForbidden();
    }

    public function test_admin_fx_console_publishes_and_deactivates_rates(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $this->get(route('admin.trades.fx'))
            ->assertOk()
            ->assertSee('Publish a rate')
            ->assertSee('Recent signature requests');

        $this->post(route('admin.trades.fx.store'), [
            'base_currency' => 'usd',
            'quote_currency' => 'att',
            'rate' => 3500,
            'source' => 'manual',
        ])->assertRedirect();

        $rate = TradeFxRate::query()->firstOrFail();
        $this->assertSame('USD', $rate->base_currency);
        $this->assertTrue($rate->is_active);

        $this->post(route('admin.trades.fx.deactivate', $rate))->assertRedirect();
        $this->assertFalse($rate->refresh()->is_active);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function signedCallback(array $payload)
    {
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $this->call('POST', '/api/v1/trade/esign/callback', [], [], [], [
            'HTTP_X_TRADE_SIGNATURE' => hash_hmac('sha256', $body, 'test-secret'),
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $body);
    }
}
