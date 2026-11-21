<?php

namespace App\Modules\Taxi\Services;

use App\Modules\Invoices\Mail\InvoiceMail;
use App\Modules\Invoices\Support\InvoiceDocument;
use App\Modules\Invoices\Support\InvoicePdf;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TaxiInvoiceService
{
    public const AUDIENCE_RIDER = 'rider';

    public const AUDIENCE_DRIVER = 'driver';

    /**
     * @return array<string, mixed>
     */
    public function receipt(TaxiRide $ride, string $audience = self::AUDIENCE_RIDER): array
    {
        $ride->loadMissing(['rider', 'driver.user', 'vehicleType', 'stops']);

        $audience = $audience === self::AUDIENCE_DRIVER
            ? self::AUDIENCE_DRIVER
            : self::AUDIENCE_RIDER;

        $discount = (int) $ride->discount_amount;
        $final = (int) ($ride->final_fare ?? $ride->agreed_fare ?? $ride->estimated_fare);
        $gross = (int) ($ride->metadata['gross_fare'] ?? ($final + $discount));
        $tip = (int) $ride->tip_amount;
        $driver = $ride->driver;

        $lineItems = collect([
            ['label' => 'Base fare', 'amount' => (int) $ride->base_fare],
            ['label' => 'Distance', 'amount' => (int) $ride->distance_fare],
            ['label' => 'Time', 'amount' => (int) $ride->time_fare],
            ['label' => 'Waiting time', 'amount' => (int) $ride->waiting_fare],
            ['label' => 'Night surcharge', 'amount' => (int) $ride->night_surcharge],
            ['label' => 'Peak surcharge', 'amount' => (int) $ride->peak_surcharge],
            ['label' => 'Weather surcharge', 'amount' => (int) $ride->weather_surcharge],
            ['label' => 'Luggage', 'amount' => (int) $ride->luggage_fee],
            ['label' => 'Tolls', 'amount' => (int) $ride->toll_fee],
            ['label' => 'Parking', 'amount' => (int) $ride->parking_fee],
        ])->filter(fn (array $item) => $item['amount'] > 0)->values()->all();

        $payload = [
            'ride_id' => $ride->id,
            'code' => $ride->code,
            'status' => $ride->status,
            'audience' => $audience,
            'document' => [
                'type' => $audience === self::AUDIENCE_DRIVER ? 'driver_statement' : 'rider_receipt',
                'label' => $audience === self::AUDIENCE_DRIVER
                    ? 'Driver statement'
                    : ($ride->isCompleted() ? 'Ride invoice' : 'Ride receipt'),
            ],
            'issued_at' => now()->toIso8601String(),
            'currency' => (string) ($ride->currency ?: config('atutu.taxi.currency', 'MMK')),
            'payment_method' => $ride->payment_method,
            'payment_reference' => $ride->payment_reference,
            'pickup' => [
                'address' => $ride->pickup_address,
                'latitude' => (float) $ride->pickup_lat,
                'longitude' => (float) $ride->pickup_lng,
            ],
            'dropoff' => [
                'address' => $ride->dropoff_address,
                'latitude' => (float) $ride->dropoff_lat,
                'longitude' => (float) $ride->dropoff_lng,
            ],
            'stops' => $ride->stops->map(fn ($stop) => [
                'sequence' => $stop->sequence,
                'address' => $stop->address,
                'status' => $stop->status,
            ])->values()->all(),
            'trip' => [
                'distance_km' => (float) $ride->distance_km,
                'actual_distance_km' => $ride->actual_distance_km,
                'duration_minutes' => (int) $ride->duration_minutes,
                'actual_duration_minutes' => $ride->actual_duration_minutes,
                'fare_basis' => $ride->fare_basis,
                'fare_mode' => $ride->fareMode(),
                'surge_multiplier' => (float) $ride->surge_multiplier,
                'requested_at' => optional($ride->created_at)->toIso8601String(),
                'started_at' => optional($ride->started_at)->toIso8601String(),
                'completed_at' => optional($ride->completed_at)->toIso8601String(),
                'cancelled_at' => optional($ride->cancelled_at)->toIso8601String(),
            ],
            'rider' => $ride->rider === null ? null : [
                'id' => $ride->rider->id,
                'name' => $ride->rider->name,
            ],
            'driver' => $driver === null ? null : [
                'id' => $driver->id,
                'name' => $driver->user?->name,
                'rating' => (float) $driver->rating_avg,
                'vehicle' => trim(implode(' ', array_filter([
                    $driver->vehicle_make,
                    $driver->vehicle_model,
                    $driver->vehicle_color,
                ]))),
                'plate_number' => $driver->plate_number,
            ],
            'vehicle_type' => $ride->vehicleType === null ? null : [
                'id' => $ride->vehicleType->id,
                'name' => $ride->vehicleType->name,
            ],
            'line_items' => $lineItems,
            'totals' => [
                'subtotal' => $gross,
                'discount' => $discount,
                'promotion_code' => $ride->promotion_code,
                'tip' => $tip,
                'total' => $final + $tip,
                'platform_fee' => (int) $ride->platform_fee,
            ],
            'rating' => [
                'rider_rating' => $ride->rider_rating,
                'rider_review' => $ride->rider_review,
                'driver_rating' => $ride->driver_rating,
                'driver_review' => $ride->driver_review,
            ],
        ];

        if ($audience === self::AUDIENCE_DRIVER) {
            $payload['earnings'] = [
                'fare' => $final,
                'tip' => $tip,
                'commission' => (int) $ride->platform_fee,
                'net' => (int) $ride->driver_earnings,
            ];
        }

        return $payload;
    }

    public function roleFor(User $user, TaxiRide $ride): ?string
    {
        if ((int) $ride->rider_id === (int) $user->id) {
            return self::AUDIENCE_RIDER;
        }

        $driverUserId = $ride->driver_id === null
            ? null
            : $ride->driver()->value('user_id');

        return $driverUserId !== null && (int) $driverUserId === (int) $user->id
            ? self::AUDIENCE_DRIVER
            : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function share(User $user, TaxiRide $ride, ?int $days = null): array
    {
        $role = $this->roleFor($user, $ride);

        if ($role === null) {
            throw ValidationException::withMessages([
                'ride' => ['You can only share your own rides.'],
            ]);
        }

        if (! $ride->isCompleted() && ! $ride->isCancelled()) {
            throw ValidationException::withMessages([
                'ride' => ['An invoice is available once the ride has ended.'],
            ]);
        }

        $maxDays = max(1, (int) config('atutu.taxi.invoice_share.max_days', 365));
        $days = $days === null
            ? max(0, (int) config('atutu.taxi.invoice_share.ttl_days', 30))
            : max(0, min($maxDays, $days));

        if ($ride->invoice_token === null || $ride->invoice_shared_by !== $role) {
            $ride->invoice_token = $this->invoiceToken();
        }

        $ride->forceFill([
            'invoice_token' => $ride->invoice_token,
            'invoice_shared_by' => $role,
            'invoice_shared_at' => now(),
            'invoice_expires_at' => $days > 0 ? now()->addDays($days) : null,
        ])->save();

        return $this->sharePayload($ride);
    }

    /**
     * @return array<string, mixed>
     */
    public function revoke(User $user, TaxiRide $ride): array
    {
        if ($this->roleFor($user, $ride) === null) {
            throw ValidationException::withMessages([
                'ride' => ['You can only stop sharing your own invoices.'],
            ]);
        }

        $ride->forceFill([
            'invoice_token' => null,
            'invoice_shared_by' => null,
            'invoice_shared_at' => null,
            'invoice_expires_at' => null,
        ])->save();

        return $this->sharePayload($ride);
    }

    /**
     * @return array<string, mixed>
     */
    public function sharePayload(TaxiRide $ride): array
    {
        $active = $ride->isInvoiceShareActive();
        $token = $active ? (string) $ride->invoice_token : null;
        $base = rtrim((string) config('app.url'), '/');

        return [
            'active' => $active,
            'token' => $token,
            'shared_by' => $active ? $ride->invoice_shared_by : null,
            'path' => $token === null ? null : '/invoice/'.$token,
            'api_path' => $token === null ? null : '/api/taxi/invoices/'.$token,
            'pdf_path' => $token === null ? null : '/api/taxi/invoices/'.$token.'/pdf',
            'url' => $token === null ? null : $base.'/invoice/'.$token,
            'expires_at' => $active ? optional($ride->invoice_expires_at)->toIso8601String() : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function publicInvoice(string $token): array
    {
        return $this->publicInvoiceFor($this->publicRide($token));
    }

    public function publicRide(string $token): TaxiRide
    {
        $ride = TaxiRide::query()
            ->with(['rider', 'driver.user', 'vehicleType', 'stops'])
            ->where('invoice_token', $token)
            ->firstOrFail();

        if (! $ride->isInvoiceShareActive()) {
            abort(404);
        }

        if (! $ride->isCompleted() && ! $ride->isCancelled()) {
            abort(404);
        }

        return $ride;
    }

    /**
     * @return array<string, mixed>
     */
    public function publicInvoiceFor(TaxiRide $ride): array
    {
        $audience = $ride->invoice_shared_by === self::AUDIENCE_DRIVER
            ? self::AUDIENCE_DRIVER
            : self::AUDIENCE_RIDER;

        $invoice = $this->receipt($ride, $audience);
        $invoice['shared_by'] = $audience;
        $invoice['shared_at'] = optional($ride->invoice_shared_at)->toIso8601String();
        $invoice['expires_at'] = optional($ride->invoice_expires_at)->toIso8601String();

        return $invoice;
    }

    /**
     * @param  array<string, mixed>  $invoice
     */
    public function document(TaxiRide $ride, array $invoice): InvoiceDocument
    {
        $items = [];

        foreach ($invoice['line_items'] ?? [] as $item) {
            $amount = (int) ($item['amount'] ?? 0);

            if ($amount !== 0) {
                $items[] = $this->documentItem((string) $item['label'], $amount);
            }
        }

        $tip = (int) ($invoice['totals']['tip'] ?? 0);

        if ($tip > 0) {
            $items[] = $this->documentItem('Tip', $tip);
        }

        if ($items === []) {
            $items[] = $this->documentItem('Taxi ride '.$ride->code, (int) ($invoice['totals']['total'] ?? 0));
        }

        $subtotal = array_sum(array_column($items, 'amount'));
        $currency = (string) ($invoice['currency'] ?? config('atutu.taxi.currency', 'MMK'));

        return new InvoiceDocument(
            service: 'taxi',
            serviceLabel: 'Taxi',
            id: (int) $ride->id,
            number: (string) $ride->code,
            status: $ride->isCancelled() ? 'cancelled' : 'paid',
            title: (string) ($invoice['document']['label'] ?? 'Ride invoice').' '.$ride->code,
            description: trim((string) $invoice['pickup']['address']).' → '.trim((string) $invoice['dropoff']['address']),
            issuedAt: ($ride->completed_at ?? $ride->created_at)?->format(DATE_ATOM),
            paidAt: $ride->isCompleted() ? $ride->completed_at?->format(DATE_ATOM) : null,
            subtotal: $subtotal,
            discount: (int) ($invoice['totals']['discount'] ?? 0),
            fee: 0,
            total: (int) ($invoice['totals']['total'] ?? 0),
            currency: $currency,
            items: $items,
            billedTo: [
                'name' => $invoice['rider']['name'] ?? null,
                'email' => null,
            ],
            counterparty: array_filter([
                'name' => $invoice['driver']['name'] ?? null,
            ]),
            meta: [
                'audience' => $invoice['audience'] ?? self::AUDIENCE_RIDER,
                'payment_method' => $invoice['payment_method'] ?? null,
                'payment_reference' => $invoice['payment_reference'] ?? null,
                'distance_km' => $invoice['trip']['actual_distance_km'] ?? $invoice['trip']['distance_km'] ?? null,
            ],
        );
    }

    public function pdf(TaxiRide $ride, array $invoice): string
    {
        return InvoicePdf::render($this->document($ride, $invoice));
    }

    public function email(User $user, TaxiRide $ride, string $recipient): void
    {
        $role = $this->roleFor($user, $ride);

        if ($role === null) {
            throw ValidationException::withMessages([
                'ride' => ['You can only email your own rides.'],
            ]);
        }

        if (! $ride->isCompleted() && ! $ride->isCancelled()) {
            throw ValidationException::withMessages([
                'ride' => ['An invoice is available once the ride has ended.'],
            ]);
        }

        $invoice = $this->receipt($ride, $role);
        $document = $this->document($ride, $invoice);

        Mail::to($recipient)->send(new InvoiceMail($document, InvoicePdf::render($document)));
    }

    /**
     * @return array{label: string, description: null, quantity: int, unit_amount: int, amount: int}
     */
    private function documentItem(string $label, int $amount): array
    {
        return [
            'label' => $label,
            'description' => null,
            'quantity' => 1,
            'unit_amount' => $amount,
            'amount' => $amount,
        ];
    }

    private function invoiceToken(): string
    {
        do {
            $token = Str::random(40);
        } while (TaxiRide::query()->where('invoice_token', $token)->exists());

        return $token;
    }
}
