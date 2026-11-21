<?php

namespace Tests\Feature;

use App\Modules\Invoices\Mail\InvoiceMail;
use App\Modules\Taxi\Models\TaxiDriver;
use App\Modules\Taxi\Models\TaxiQuote;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Taxi\Models\TaxiVehicleType;
use App\Modules\Users\Models\User;
use Database\Seeders\TaxiSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TaxiInvoiceShareTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TaxiSeeder::class);
        $this->travelTo(Carbon::parse('2026-11-17 08:00:00'));
        config([
            'atutu.taxi.surge_enabled' => false,
            'atutu.taxi.auto_approve_drivers' => false,
            'atutu.taxi.weather_surcharge_bps' => 0,
            'atutu.taxi.invoice_share.ttl_days' => 30,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @return array{0: User, 1: TaxiDriver}
     */
    private function makeDriver(): array
    {
        $user = User::factory()->create();

        $driver = TaxiDriver::query()->create([
            'user_id' => $user->id,
            'status' => TaxiDriver::STATUS_APPROVED,
            'online' => true,
            'vehicle_type_id' => TaxiVehicleType::query()->where('code', 'economy')->value('id'),
            'vehicle_make' => 'Toyota',
            'vehicle_model' => 'Prius',
            'vehicle_color' => 'White',
            'vehicle_year' => 2020,
            'plate_number' => 'YGN 1234',
            'license_number' => 'LIC-123456',
            'current_lat' => 16.8419,
            'current_lng' => 96.1745,
            'location_updated_at' => now(),
            'approved_at' => now(),
        ]);

        return [$user, $driver];
    }

    /**
     * @return array{ride: TaxiRide, driver: User}
     */
    private function completedRide(User $rider): array
    {
        [$driverUser] = $this->makeDriver();

        Sanctum::actingAs($rider);

        $quote = $this->postJson('/api/taxi/quotes', [
            'vehicle_type_id' => TaxiVehicleType::query()->where('code', 'economy')->value('id'),
            'payment_method' => TaxiQuote::PAYMENT_CASH,
            'pickup_lat' => 16.8409,
            'pickup_lng' => 96.1735,
            'pickup_address' => 'Sule Pagoda, Yangon',
            'dropoff_lat' => 16.8667,
            'dropoff_lng' => 96.1950,
            'dropoff_address' => 'Shwedagon Pagoda, Yangon',
        ])->assertCreated()->json('quote');

        $ride = $this->postJson('/api/taxi/rides', ['quote_id' => $quote['id']])
            ->assertCreated()
            ->json('ride');

        Sanctum::actingAs($driverUser);
        $offer = $this->getJson('/api/taxi/driver/offers')->json('data.0');
        $this->postJson('/api/taxi/driver/offers/'.$offer['id'].'/accept')->assertOk();
        $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/arrive')->assertOk();
        $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/start', [
            'pin' => TaxiRide::query()->findOrFail($ride['id'])->pickup_pin,
        ])->assertOk();
        $this->postJson('/api/taxi/driver/rides/'.$ride['id'].'/complete')->assertOk();

        return ['ride' => TaxiRide::query()->findOrFail($ride['id']), 'driver' => $driverUser];
    }

    public function test_riders_share_a_public_invoice_that_can_be_revoked(): void
    {
        $rider = User::factory()->create(['name' => 'Aung Aung']);
        ['ride' => $ride] = $this->completedRide($rider);

        Sanctum::actingAs($rider);

        $receipt = $this->getJson('/api/taxi/rides/'.$ride->id.'/receipt')
            ->assertOk()
            ->assertJsonPath('receipt.audience', 'rider')
            ->assertJsonPath('receipt.document.type', 'rider_receipt')
            ->assertJsonPath('receipt.document.label', 'Ride invoice')
            ->assertJsonPath('share.active', false)
            ->json('receipt');

        $this->assertSame('Aung Aung', $receipt['rider']['name']);
        $this->assertArrayNotHasKey('phone', $receipt['rider']);
        $this->assertArrayNotHasKey('email', $receipt['rider']);

        $share = $this->postJson('/api/taxi/rides/'.$ride->id.'/invoice/share', ['days' => 7])
            ->assertOk()
            ->assertJsonPath('share.active', true)
            ->assertJsonPath('share.shared_by', 'rider')
            ->json('share');

        $this->assertSame(40, strlen($share['token']));
        $this->assertSame('/invoice/'.$share['token'], $share['path']);
        $this->assertStringContainsString($share['token'], $share['url']);
        $this->assertNotNull($share['expires_at']);

        $this->getJson('/api/taxi/invoices/'.$share['token'])
            ->assertOk()
            ->assertJsonPath('invoice.code', $ride->code)
            ->assertJsonPath('invoice.audience', 'rider')
            ->assertJsonPath('invoice.shared_by', 'rider')
            ->assertJsonPath('invoice.totals.total', (int) $ride->final_fare);

        $this->get('/invoice/'.$share['token'])
            ->assertOk()
            ->assertSee($ride->code)
            ->assertSee('noindex', false);

        $pdf = $this->get('/api/taxi/invoices/'.$share['token'].'/pdf?download=1')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->assertStringStartsWith('%PDF-1.4', (string) $pdf->getContent());

        $stranger = User::factory()->create();
        Sanctum::actingAs($stranger);
        $this->postJson('/api/taxi/rides/'.$ride->id.'/invoice/share')
            ->assertStatus(422)
            ->assertJsonValidationErrors('ride');

        Sanctum::actingAs($rider);
        $this->deleteJson('/api/taxi/rides/'.$ride->id.'/invoice/share')
            ->assertOk()
            ->assertJsonPath('revoked', true)
            ->assertJsonPath('share.active', false);

        $this->getJson('/api/taxi/invoices/'.$share['token'])->assertNotFound();
        $this->get('/invoice/'.$share['token'])->assertNotFound();
    }

    public function test_driver_statements_include_earnings_and_drivers_can_share_them(): void
    {
        $rider = User::factory()->create();
        ['ride' => $ride, 'driver' => $driverUser] = $this->completedRide($rider);

        Sanctum::actingAs($driverUser);

        $receipt = $this->getJson('/api/taxi/rides/'.$ride->id.'/receipt')
            ->assertOk()
            ->assertJsonPath('receipt.audience', 'driver')
            ->assertJsonPath('receipt.document.type', 'driver_statement')
            ->json('receipt');

        $this->assertSame((int) $ride->driver_earnings, $receipt['earnings']['net']);
        $this->assertSame((int) $ride->platform_fee, $receipt['earnings']['commission']);

        $share = $this->postJson('/api/taxi/rides/'.$ride->id.'/invoice/share')
            ->assertOk()
            ->assertJsonPath('share.shared_by', 'driver')
            ->json('share');

        $this->getJson('/api/taxi/invoices/'.$share['token'])
            ->assertOk()
            ->assertJsonPath('invoice.audience', 'driver')
            ->assertJsonPath('invoice.shared_by', 'driver')
            ->assertJsonPath('invoice.earnings.net', (int) $ride->driver_earnings);

        $this->getJson('/api/invoices?service=taxi')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.meta.audience', 'driver')
            ->assertJsonPath('data.0.meta.earnings.net', (int) $ride->driver_earnings);

        $this->getJson('/api/invoices/taxi/'.$ride->id)
            ->assertOk()
            ->assertJsonPath('data.number', $ride->code);
    }

    public function test_invoice_links_are_only_available_after_the_ride_ends(): void
    {
        $rider = User::factory()->create();
        Sanctum::actingAs($rider);

        $quote = $this->postJson('/api/taxi/quotes', [
            'vehicle_type_id' => TaxiVehicleType::query()->where('code', 'economy')->value('id'),
            'payment_method' => TaxiQuote::PAYMENT_CASH,
            'pickup_lat' => 16.8409,
            'pickup_lng' => 96.1735,
            'pickup_address' => 'Sule Pagoda, Yangon',
            'dropoff_lat' => 16.8667,
            'dropoff_lng' => 96.1950,
            'dropoff_address' => 'Shwedagon Pagoda, Yangon',
        ])->assertCreated()->json('quote');

        $ride = $this->postJson('/api/taxi/rides', ['quote_id' => $quote['id']])
            ->assertCreated()
            ->json('ride');

        $this->getJson('/api/invoices?service=taxi')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        $this->getJson('/api/invoices/taxi/'.$ride['id'])->assertNotFound();

        $this->postJson('/api/taxi/rides/'.$ride['id'].'/invoice/share')
            ->assertStatus(422)
            ->assertJsonValidationErrors('ride');
    }

    public function test_invoice_links_stop_working_after_they_expire(): void
    {
        $rider = User::factory()->create();
        ['ride' => $ride] = $this->completedRide($rider);

        Sanctum::actingAs($rider);

        $share = $this->postJson('/api/taxi/rides/'.$ride->id.'/invoice/share', ['days' => 1])
            ->assertOk()
            ->json('share');

        $this->getJson('/api/taxi/invoices/'.$share['token'])->assertOk();

        $this->travel(2)->days();

        $this->getJson('/api/taxi/invoices/'.$share['token'])->assertNotFound();
        $this->get('/invoice/'.$share['token'])->assertNotFound();
    }

    public function test_invoices_can_be_emailed_to_any_recipient_with_a_pdf(): void
    {
        Mail::fake();

        $rider = User::factory()->create(['email' => 'rider@example.com']);
        ['ride' => $ride] = $this->completedRide($rider);

        Sanctum::actingAs($rider);

        $this->postJson('/api/taxi/rides/'.$ride->id.'/invoice/email', [
            'email' => 'accounting@example.com',
        ])
            ->assertOk()
            ->assertJsonPath('sent', true)
            ->assertJsonPath('to', 'accounting@example.com');

        Mail::assertSent(InvoiceMail::class, function (InvoiceMail $mail) use ($ride): bool {
            return $mail->document->service === 'taxi'
                && $mail->document->number === $ride->code
                && str_starts_with($mail->pdf, '%PDF-1.4')
                && str_ends_with($mail->filename(), '.pdf');
        });
    }
}
