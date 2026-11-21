<?php

namespace Tests\Feature;

use App\Modules\Donations\Models\Donation;
use App\Modules\Donations\Models\DonationCampaign;
use App\Modules\Invoices\Mail\InvoiceMail;
use App\Modules\Shop\Models\Order;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class InvoiceApiTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'email' => 'invoices-'.Str::lower(Str::random(8)).'@example.com',
        ], $attributes));
    }

    private function order(User $user, array $attributes = []): Order
    {
        return Order::query()->create(array_merge([
            'user_id' => $user->id,
            'number' => 'AT-ORD-'.Str::upper(Str::random(8)),
            'status' => Order::STATUS_COMPLETED,
            'payment_status' => Order::PAYMENT_PAID,
            'subtotal' => 2500,
            'shipping_fee' => 500,
            'discount_total' => 0,
            'total' => 3000,
            'currency' => 'ATT',
            'shipping_address' => [
                'name' => 'Aung Aung',
                'phone' => '09777777777',
                'address' => 'No. 12, Bogyoke Road',
                'city' => 'Yangon',
            ],
            'placed_at' => now()->subDays(2),
            'paid_at' => now()->subDays(2),
        ], $attributes));
    }

    private function donation(User $user, array $attributes = []): Donation
    {
        $campaign = DonationCampaign::query()->create([
            'title' => 'Clean water',
            'slug' => 'clean-water-'.Str::lower(Str::random(8)),
            'organization' => 'Mingalar Foundation',
            'category' => DonationCampaign::CATEGORY_COMMUNITY,
            'goal_amount' => 100000,
            'currency' => 'ATT',
            'is_active' => true,
        ]);

        return Donation::query()->create(array_merge([
            'reference' => 'DON-'.Str::upper(Str::random(10)),
            'donation_campaign_id' => $campaign->id,
            'user_id' => $user->id,
            'amount' => 10000,
            'currency' => 'ATT',
            'anonymous' => false,
            'status' => Donation::STATUS_COMPLETED,
        ], $attributes));
    }

    public function test_guests_cannot_list_invoices(): void
    {
        $this->getJson('/api/v1/invoices')
            ->assertUnauthorized()
            ->assertJsonPath('success', false);
    }

    public function test_users_only_see_their_own_paid_records(): void
    {
        $owner = self::user();
        $other = self::user();

        self::order($owner);
        self::donation($owner);
        self::order($other);

        $token = $owner->createToken('iPhone')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/invoices')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('meta.total', 2);

        $services = collect($response->json('data'))->pluck('service')->sort()->values()->all();

        $this->assertSame(['donations', 'shop'], $services);
        $this->assertSame('Shop', $response->json('meta.services.shop'));
        $this->assertSame('Donations', $response->json('meta.services.donations'));

        $otherToken = $other->createToken('Pixel')->plainTextToken;

        $this->app['auth']->forgetGuards();

        $this->withHeader('Authorization', 'Bearer '.$otherToken)
            ->getJson('/api/v1/invoices')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.service', 'shop');
    }

    public function test_the_list_supports_service_status_search_and_pagination(): void
    {
        $user = self::user();
        $paid = self::order($user);
        self::order($user, [
            'number' => 'AT-ORD-CANCELLED1',
            'payment_status' => Order::PAYMENT_UNPAID,
            'status' => Order::STATUS_CANCELLED,
        ]);
        self::donation($user);

        $token = $user->createToken('iPhone')->plainTextToken;
        $auth = ['Authorization' => 'Bearer '.$token];

        $this->withHeaders($auth)
            ->getJson('/api/v1/invoices?service=shop&status=paid')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.number', $paid->number);

        $this->withHeaders($auth)
            ->getJson('/api/v1/invoices?q='.urlencode($paid->number))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.number', $paid->number);

        $this->withHeaders($auth)
            ->getJson('/api/v1/invoices?per_page=1&page=2')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.has_more', true)
            ->assertJsonCount(1, 'data');

        $this->withHeaders($auth)
            ->getJson('/api/v1/invoices?from='.now()->addDays(5)->toDateString())
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        $this->withHeaders($auth)
            ->getJson('/api/v1/invoices?service=unknown')
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_users_can_open_a_receipt_as_json_html_and_pdf(): void
    {
        $user = self::user(['name' => 'Aung Aung']);
        $order = self::order($user, ['number' => 'AT-ORD-123ABC']);
        $token = $user->createToken('iPhone')->plainTextToken;
        $auth = ['Authorization' => 'Bearer '.$token];

        $this->withHeaders($auth)
            ->getJson('/api/v1/invoices/shop/'.$order->id)
            ->assertOk()
            ->assertJsonPath('data.number', 'AT-ORD-123ABC')
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.total', 3000)
            ->assertJsonPath('data.formatted.total', '3,000 ATT')
            ->assertJsonPath('data.billed_to.name', 'Aung Aung');

        $this->withHeaders($auth)
            ->get('/api/v1/invoices/shop/'.$order->id.'/document')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertSee('AT-ORD-123ABC')
            ->assertSee('Download PDF');

        $pdf = $this->withHeaders($auth)
            ->get('/api/v1/invoices/shop/'.$order->id.'/pdf')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->assertStringStartsWith('%PDF-1.4', (string) $pdf->getContent());
        $this->assertStringContainsString('AT-ORD-123ABC', (string) $pdf->getContent());

        $this->withHeaders($auth)
            ->get('/api/v1/invoices/shop/'.$order->id.'/pdf?download=1')
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="shop-at-ord-123abc.pdf"');
    }

    public function test_users_cannot_open_someone_elses_receipt(): void
    {
        $owner = self::user();
        $intruder = self::user();
        $order = self::order($owner);

        $token = $intruder->createToken('Pixel')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/invoices/shop/'.$order->id)
            ->assertNotFound();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/invoices/unknown/'.$order->id)
            ->assertNotFound();
    }

    public function test_receipts_can_be_emailed_with_a_pdf_attachment(): void
    {
        Mail::fake();

        $user = self::user(['email' => 'receipts@example.com']);
        $order = self::order($user);
        $token = $user->createToken('iPhone')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/invoices/shop/'.$order->id.'/email')
            ->assertOk()
            ->assertJsonPath('data.sent', true)
            ->assertJsonPath('data.to', 'receipts@example.com');

        Mail::assertSent(InvoiceMail::class, function (InvoiceMail $mail) use ($order): bool {
            return $mail->document->id === $order->id
                && $mail->document->number === $order->number
                && str_starts_with($mail->pdf, '%PDF-1.4')
                && str_ends_with($mail->filename(), '.pdf');
        });
    }

    public function test_emailing_a_receipt_requires_an_account_email(): void
    {
        Mail::fake();

        $user = self::user(['email' => null]);
        $order = self::order($user);
        $token = $user->createToken('Feature phone')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/invoices/shop/'.$order->id.'/email')
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        Mail::assertNothingSent();
    }
}
