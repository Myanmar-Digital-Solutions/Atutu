<?php

namespace Tests\Feature;

use App\Modules\Invoices\Mail\InvoiceMail;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Taxi\Models\TaxiVehicleType;
use App\Modules\Users\Models\User;
use Database\Seeders\TaxiSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TaxiInvoiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TaxiSeeder::class);
    }

    private function ride(User $rider, array $attributes = []): TaxiRide
    {
        return TaxiRide::query()->create(array_merge([
            'code' => 'TXI-'.Str::upper(Str::random(6)),
            'rider_id' => $rider->id,
            'vehicle_type_id' => TaxiVehicleType::query()->where('code', 'economy')->value('id'),
            'status' => TaxiRide::STATUS_COMPLETED,
            'pickup_lat' => 16.8409,
            'pickup_lng' => 96.1735,
            'pickup_address' => 'Sule Pagoda',
            'dropoff_lat' => 16.8661,
            'dropoff_lng' => 96.1951,
            'dropoff_address' => 'Shwedagon Pagoda',
            'distance_km' => 5.2,
            'duration_minutes' => 18,
            'base_fare' => 1500,
            'distance_fare' => 3000,
            'time_fare' => 500,
            'final_fare' => 5000,
            'estimated_fare' => 5000,
            'currency' => 'ATT',
            'completed_at' => now(),
        ], $attributes));
    }

    public function test_riders_can_share_a_completed_ride_invoice(): void
    {
        $rider = User::factory()->create();
        $ride = self::ride($rider);

        Sanctum::actingAs($rider);

        $response = $this->postJson('/api/taxi/rides/'.$ride->id.'/invoice/share', ['days' => 7])
            ->assertOk()
            ->assertJsonPath('share.active', true)
            ->assertJsonPath('share.shared_by', 'rider');

        $token = $response->json('share.token');

        $this->assertIsString($token);
        $this->assertSame(40, strlen($token));
        $this->assertNotNull($ride->fresh()->invoice_expires_at);

        $this->getJson('/api/taxi/invoices/'.$token)
            ->assertOk()
            ->assertJsonPath('invoice.code', $ride->code)
            ->assertJsonPath('invoice.audience', 'rider')
            ->assertJsonPath('invoice.totals.total', 5000);

        $pdf = $this->get('/api/taxi/invoices/'.$token.'/pdf')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->assertStringStartsWith('%PDF-1.4', (string) $pdf->getContent());

        $this->get('/invoice/'.$token)
            ->assertOk()
            ->assertSee($ride->code);
    }

    public function test_incomplete_rides_cannot_be_shared(): void
    {
        $rider = User::factory()->create();
        $ride = self::ride($rider, [
            'status' => TaxiRide::STATUS_IN_PROGRESS,
            'completed_at' => null,
        ]);

        Sanctum::actingAs($rider);

        $this->postJson('/api/taxi/rides/'.$ride->id.'/invoice/share')
            ->assertStatus(422)
            ->assertJsonValidationErrors('ride');
    }

    public function test_other_users_cannot_share_or_email_someone_elses_invoice(): void
    {
        $rider = User::factory()->create();
        $stranger = User::factory()->create();
        $ride = self::ride($rider);

        Sanctum::actingAs($stranger);

        $this->postJson('/api/taxi/rides/'.$ride->id.'/invoice/share')
            ->assertStatus(422)
            ->assertJsonValidationErrors('ride');

        $this->postJson('/api/taxi/rides/'.$ride->id.'/invoice/email', ['email' => 'stranger@example.com'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('ride');
    }

    public function test_riders_can_email_the_invoice_pdf(): void
    {
        Mail::fake();

        $rider = User::factory()->create();
        $ride = self::ride($rider);

        Sanctum::actingAs($rider);

        $this->postJson('/api/taxi/rides/'.$ride->id.'/invoice/email', ['email' => 'rider@example.com'])
            ->assertOk()
            ->assertJsonPath('sent', true)
            ->assertJsonPath('to', 'rider@example.com');

        Mail::assertSent(InvoiceMail::class, function (InvoiceMail $mail) use ($ride): bool {
            return $mail->document->service === 'taxi'
                && $mail->document->number === $ride->code
                && str_starts_with($mail->pdf, '%PDF-1.4');
        });
    }

    public function test_revoked_and_expired_links_no_longer_resolve(): void
    {
        $rider = User::factory()->create();
        $ride = self::ride($rider);

        Sanctum::actingAs($rider);

        $token = $this->postJson('/api/taxi/rides/'.$ride->id.'/invoice/share')->json('share.token');

        $this->deleteJson('/api/taxi/rides/'.$ride->id.'/invoice/share')
            ->assertOk()
            ->assertJsonPath('revoked', true)
            ->assertJsonPath('share.active', false);

        $this->getJson('/api/taxi/invoices/'.$token)->assertNotFound();

        $ride->forceFill([
            'invoice_token' => $token,
            'invoice_shared_by' => 'rider',
            'invoice_shared_at' => now(),
            'invoice_expires_at' => now()->subMinute(),
        ])->save();

        $this->getJson('/api/taxi/invoices/'.$token)->assertNotFound();
    }
}
