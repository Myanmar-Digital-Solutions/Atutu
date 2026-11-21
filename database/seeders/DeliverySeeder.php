<?php

namespace Database\Seeders;

use App\Modules\Delivery\Models\CourierPartner;
use App\Modules\Delivery\Models\Delivery;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

class DeliverySeeder extends Seeder
{
    public function run(): void
    {
        $aung = User::query()->byPhone('+959100000001')->first();
        $su = User::query()->byPhone('+959100000002')->first();

        if ($aung === null && $su === null) {
            return;
        }

        $partners = [];

        if ($aung !== null) {
            $vendor = Vendor::query()->updateOrCreate(
                ['user_id' => $aung->id],
                [
                    'name' => 'Aung Logistics',
                    'slug' => 'aung-logistics',
                    'description' => 'Same-day documents and small parcels across Yangon.',
                    'phone' => '+95 9 100 000 001',
                    'status' => Vendor::STATUS_ACTIVE,
                    'is_verified' => true,
                ],
            );

            $partners['aung'] = CourierPartner::query()->updateOrCreate(
                ['user_id' => $aung->id],
                [
                    'vendor_id' => $vendor->id,
                    'name' => 'Aung Express',
                    'tagline' => 'Same-day documents across Yangon',
                    'phone' => '+95 9 100 000 001',
                    'color' => '#0d9488',
                    'base_fee' => 2500,
                    'per_kg' => 600,
                    'per_km' => 220,
                    'status' => CourierPartner::STATUS_ACTIVE,
                ],
            );
        }

        if ($su !== null) {
            $vendor = Vendor::query()->updateOrCreate(
                ['user_id' => $su->id],
                [
                    'name' => 'Golden Duck Bistro',
                    'slug' => 'golden-duck-bistro',
                    'description' => 'Neighbourhood bistro with a citywide delivery fleet.',
                    'phone' => '+95 9 100 000 002',
                    'status' => Vendor::STATUS_ACTIVE,
                    'is_verified' => true,
                ],
            );

            $partners['su'] = CourierPartner::query()->updateOrCreate(
                ['user_id' => $su->id],
                [
                    'vendor_id' => $vendor->id,
                    'name' => 'Golden Duck Couriers',
                    'tagline' => 'Food and parcel runs, citywide',
                    'phone' => '+95 9 100 000 002',
                    'color' => '#f59e0b',
                    'base_fee' => 2800,
                    'per_kg' => 650,
                    'per_km' => 240,
                    'status' => CourierPartner::STATUS_ACTIVE,
                ],
            );
        }

        $aungPartner = $partners['aung'] ?? null;
        $suPartner = $partners['su'] ?? null;

        $samples = [
            [
                'user' => $aung,
                'partner' => $suPartner,
                'code' => 'ATD-DEMO0001',
                'service' => 'same_day',
                'service_label' => 'Same day',
                'status' => Delivery::STATUS_DELIVERED,
                'pickup' => ['Aung Aung', '+95 9 100 000 001', 'No. 21, Pansodan Street, Kyauktada'],
                'dropoff' => ['Su Su', '+95 9 100 000 002', 'No. 3, Inya Road, Hlaing'],
                'parcel_type' => 'document',
                'size' => 'small',
                'weight' => 0.5,
                'fee' => 7200,
                'distance' => 9.4,
                'created' => now()->subDays(2)->setTime(9, 20),
                'events' => [
                    [Delivery::STATUS_CONFIRMED, 'Booking confirmed', '{courier} will collect the parcel.', now()->subDays(2)->setTime(9, 20)],
                    [Delivery::STATUS_PICKED_UP, 'Parcel picked up', 'Collected from Kyauktada.', now()->subDays(2)->setTime(10, 5)],
                    [Delivery::STATUS_IN_TRANSIT, 'In transit', 'On the way across town.', now()->subDays(2)->setTime(10, 40)],
                    [Delivery::STATUS_DELIVERED, 'Delivered', 'Signed for by Su Su.', now()->subDays(2)->setTime(14, 15)],
                ],
                'driver' => ['Ko Min', '+95 9 771 234 567'],
                'pod' => ['Su Su', 'Handed to the recipient at the lobby.', 16.8481, 96.1172],
                'rating' => [5, 'Fast, careful and well packed.'],
            ],
            [
                'user' => $aung,
                'partner' => $suPartner,
                'code' => 'ATD-DEMO0002',
                'service' => 'standard',
                'service_label' => 'Standard',
                'status' => Delivery::STATUS_IN_TRANSIT,
                'pickup' => ['Aung Aung', '+95 9 100 000 001', 'No. 45, Kyuntaw Street, Sanchaung'],
                'dropoff' => ['Mandalay office', '+95 2 345 6789', 'No. 26, 78th Street, Chanayethazan'],
                'parcel_type' => 'parcel',
                'size' => 'medium',
                'weight' => 4.2,
                'fee' => 12500,
                'distance' => 24.5,
                'created' => now()->subDay()->setTime(15, 10),
                'events' => [
                    [Delivery::STATUS_CONFIRMED, 'Booking confirmed', '{courier} will collect the parcel.', now()->subDay()->setTime(15, 10)],
                    [Delivery::STATUS_PICKED_UP, 'Parcel picked up', 'Collected from Sanchaung.', now()->subDay()->setTime(17, 35)],
                    [Delivery::STATUS_IN_TRANSIT, 'In transit', 'Left the Yangon sorting hub.', now()->subHours(4)],
                ],
                'driver' => ['Ko Zaw', '+95 9 772 345 678'],
                'live' => [
                    ['lat' => 16.8123, 'lng' => 96.1394, 'ago' => 48, 'speed' => 28],
                    ['lat' => 16.8241, 'lng' => 96.1378, 'ago' => 31, 'speed' => 34],
                    ['lat' => 16.8388, 'lng' => 96.1361, 'ago' => 12, 'speed' => 31],
                ],
            ],
            [
                'user' => $su,
                'partner' => $aungPartner,
                'code' => 'ATD-DEMO0003',
                'service' => 'express',
                'service_label' => 'Express',
                'status' => Delivery::STATUS_OUT_FOR_DELIVERY,
                'pickup' => ['Golden Duck Bistro', '+95 9 100 000 002', 'No. 45, Kyuntaw Street, Sanchaung'],
                'dropoff' => ['DICA office', '+95 1 658 901', 'No. 1, Thitsar Road, Yankin'],
                'parcel_type' => 'document',
                'size' => 'small',
                'weight' => 0.3,
                'fee' => 15600,
                'distance' => 7.1,
                'created' => now()->setTime(8, 5),
                'events' => [
                    [Delivery::STATUS_CONFIRMED, 'Booking confirmed', '{courier} will collect the envelope.', now()->setTime(8, 5)],
                    [Delivery::STATUS_PICKED_UP, 'Parcel picked up', 'Collected from Sanchaung.', now()->setTime(8, 40)],
                    [Delivery::STATUS_IN_TRANSIT, 'In transit', 'At the Yangon express hub.', now()->setTime(9, 25)],
                    [Delivery::STATUS_OUT_FOR_DELIVERY, 'Out for delivery', 'Courier is heading to Yankin.', now()->setTime(10, 50)],
                ],
                'driver' => ['Ma Thiri', '+95 9 773 456 789'],
                'live' => [
                    ['lat' => 16.8082, 'lng' => 96.1448, 'ago' => 22, 'speed' => 24],
                    ['lat' => 16.8189, 'lng' => 96.1502, 'ago' => 11, 'speed' => 27],
                    ['lat' => 16.8262, 'lng' => 96.1554, 'ago' => 2, 'speed' => 25],
                ],
            ],
        ];

        foreach ($samples as $sample) {
            if ($sample['user'] === null) {
                continue;
            }

            $partner = $sample['partner'];
            $events = $sample['events'];

            $times = [];
            foreach ($events as [$status, , , $when]) {
                $times[$status] = $when;
            }

            $confirmed = $times[Delivery::STATUS_CONFIRMED] ?? now();
            [$driverName, $driverPhone] = $sample['driver'] ?? [null, null];

            $lifecycle = [
                'driver_name' => $driverName,
                'driver_phone' => $driverPhone,
                'accepted_at' => $confirmed->copy()->addMinutes(3),
                'picked_up_at' => $times[Delivery::STATUS_PICKED_UP] ?? null,
                'in_transit_at' => $times[Delivery::STATUS_IN_TRANSIT] ?? null,
                'arrived_at' => $times[Delivery::STATUS_OUT_FOR_DELIVERY] ?? null,
                'delivered_at' => $times[Delivery::STATUS_DELIVERED] ?? null,
            ];

            if (isset($sample['pod'])) {
                [$recipient, $podNotes, $podLat, $podLng] = $sample['pod'];
                $lifecycle += [
                    'recipient_name' => $recipient,
                    'pod_notes' => $podNotes,
                    'pod_lat' => $podLat,
                    'pod_lng' => $podLng,
                ];
            }

            if (isset($sample['rating'])) {
                [$score, $ratingNote] = $sample['rating'];
                $lifecycle += [
                    'rating' => $score,
                    'rating_note' => $ratingNote,
                    'rated_at' => ($times[Delivery::STATUS_DELIVERED] ?? $confirmed)->copy()->addHours(2),
                ];
            }

            $live = $sample['live'] ?? [];
            if ($live !== []) {
                $last = end($live);
                $lifecycle += [
                    'current_lat' => $last['lat'],
                    'current_lng' => $last['lng'],
                    'location_updated_at' => now()->subMinutes((int) $last['ago']),
                ];
            }

            $existing = Delivery::query()->where('code', $sample['code'])->first();

            if ($existing !== null) {
                if ($existing->courier_partner_id === null && $partner !== null) {
                    $existing->forceFill([
                        'courier_partner_id' => $partner->id,
                        'courier' => $partner->displayKey(),
                        'courier_name' => $partner->name,
                    ])->save();
                }

                $patch = array_filter(
                    $lifecycle,
                    fn ($value, $key) => $value !== null && $existing->{$key} === null,
                    ARRAY_FILTER_USE_BOTH,
                );
                if ($patch !== []) {
                    $existing->forceFill($patch)->save();
                }

                $delivery = $existing;
            } else {
                $created = Carbon::parse($sample['created']);

                $delivery = new Delivery([
                    'user_id' => $sample['user']->id,
                    'courier_partner_id' => $partner?->id,
                    'code' => $sample['code'],
                    'courier' => $partner?->displayKey() ?? 'partner',
                    'courier_name' => $partner?->name ?? 'Courier partner',
                    'service' => $sample['service'],
                    'service_label' => $sample['service_label'],
                    'status' => $sample['status'],
                    'pickup_name' => $sample['pickup'][0],
                    'pickup_phone' => $sample['pickup'][1],
                    'pickup_address' => $sample['pickup'][2],
                    'dropoff_name' => $sample['dropoff'][0],
                    'dropoff_phone' => $sample['dropoff'][1],
                    'dropoff_address' => $sample['dropoff'][2],
                    'parcel_type' => $sample['parcel_type'],
                    'size' => $sample['size'],
                    'weight_kg' => $sample['weight'],
                    'declared_value' => 0,
                    'distance_km' => $sample['distance'],
                    'fee' => $sample['fee'],
                    'currency' => (string) config('delivery.currency', 'MMK'),
                    'payment_method' => 'cash',
                    'estimated_delivery_at' => $sample['status'] === Delivery::STATUS_DELIVERED
                        ? $created->copy()->addHours(6)
                        : now()->addHours(8),
                ]);
                $delivery->forceFill($lifecycle);
                $delivery->forceFill(['created_at' => $created, 'updated_at' => $created])->save();

                $courierName = $partner?->name ?? 'The courier';

                foreach ($events as [$status, $label, $note, $when]) {
                    $delivery->events()->create([
                        'status' => $status,
                        'label' => $label,
                        'note' => str_replace('{courier}', $courierName, $note),
                        'occurred_at' => $when,
                    ]);
                }
            }

            if ($live !== [] && $delivery->trackPoints()->count() === 0) {
                foreach ($live as $point) {
                    $delivery->trackPoints()->create([
                        'latitude' => $point['lat'],
                        'longitude' => $point['lng'],
                        'speed_kph' => $point['speed'] ?? null,
                        'recorded_at' => now()->subMinutes((int) $point['ago']),
                    ]);
                }
            }

            if (isset($sample['pod']) && $delivery->proofs()->count() === 0) {
                $this->seedProofs($delivery);
            }
        }
    }

    private function seedProofs(Delivery $delivery): void
    {
        if (! function_exists('imagecreatetruecolor')) {
            return;
        }

        $disk = Storage::disk((string) config('delivery.pod.disk', 'local'));
        $directory = trim((string) config('delivery.pod.prefix', 'delivery-proofs'), '/').'/'.$delivery->id;
        $stamp = ($delivery->delivered_at ?? now())->format('M j, Y H:i');

        // Demo deliveries show the eight-proof gallery: seven photos plus the
        // signature, which also counts against the configured cap.
        $maxProofs = max(1, (int) config('delivery.pod.max_photos', 8));
        $captions = [
            'Parcel at the drop-off',
            'Handed to the recipient',
            'Box seal intact',
            'Shipping label',
            'Parcel in hand',
            'Doorstep drop',
            'Recipient at the door',
        ];

        $proofs = [];
        foreach ($captions as $caption) {
            if (count($proofs) >= $maxProofs - 1) {
                break;
            }
            $proofs[] = ['kind' => 'photo', 'caption' => $caption];
        }

        if (count($proofs) < $maxProofs) {
            $proofs[] = ['kind' => 'signature', 'caption' => 'Recipient signature'];
        }

        foreach ($proofs as $index => $proof) {
            $path = $directory.'/demo-'.($index + 1).'.jpg';

            if (! $disk->exists($path)) {
                $disk->put($path, $this->proofImage(
                    $proof['caption'],
                    $stamp,
                    $delivery->recipient_name ?? 'Recipient',
                    $proof['kind'] === 'signature',
                    $index,
                ));
            }

            $delivery->proofs()->create([
                'kind' => $proof['kind'],
                'path' => $path,
                'mime' => 'image/jpeg',
                'size' => (int) $disk->size($path),
                'width' => 800,
                'height' => 600,
            ]);
        }
    }

    private function proofImage(string $caption, string $stamp, string $recipient, bool $signature, int $variant = 0): string
    {
        $width = 800;
        $height = 600;
        $image = imagecreatetruecolor($width, $height);

        if ($signature) {
            $paper = imagecolorallocate($image, 250, 248, 240);
            $ink = imagecolorallocate($image, 30, 41, 59);
            $muted = imagecolorallocate($image, 100, 116, 139);
            imagefilledrectangle($image, 0, 0, $width, $height, $paper);
            imagerectangle($image, 24, 24, $width - 24, $height - 24, $muted);
            imagestring($image, 5, 48, 48, 'RECIPIENT SIGNATURE', $ink);
            imagestring($image, 3, 48, 84, 'Signed on delivery', $muted);

            imagesetthickness($image, 3);
            $previous = null;
            for ($x = 90; $x <= 700; $x += 4) {
                $y = (int) (330 + sin(($x - 90) / 60) * 55 - (($x - 90) / 700) * 40);
                if ($previous !== null) {
                    imageline($image, $previous[0], $previous[1], $x, $y, $ink);
                }
                $previous = [$x, $y];
            }
            imagesetthickness($image, 1);
            imageline($image, 90, 430, 700, 430, $muted);
            imagestring($image, 4, 90, 448, $recipient, $ink);
            imagestring($image, 3, 90, 480, $stamp, $muted);

            return $this->encodeJpeg($image);
        }

        $shift = ($variant % 4) * 14;

        for ($y = 0; $y < $height; $y++) {
            $shade = (int) (225 - ($variant % 3) * 4 - ($y / $height) * 35);
            $line = imagecolorallocate($image, $shade - 10, $shade, $shade + 6);
            imageline($image, 0, $y, $width, $y, $line);
        }

        $ground = imagecolorallocate($image, 203, 213, 225);
        imagefilledrectangle($image, 0, 430, $width, $height, $ground);
        $shadow = imagecolorallocate($image, 148, 163, 184);
        imagefilledellipse($image, 400 + $shift, 470, 420, 70, $shadow);

        $box = imagecolorallocate($image, 180, 116, 56);
        $flap = imagecolorallocate($image, 146, 90, 40);
        $tape = imagecolorallocate($image, 246, 238, 205);
        imagefilledrectangle($image, 240 + $shift, 250, 560 + $shift, 470, $box);
        imagefilledrectangle($image, 240 + $shift, 250, 560 + $shift, 288, $flap);
        imagefilledrectangle($image, 384 + $shift, 250, 416 + $shift, 470, $tape);
        imagestring($image, 4, 262 + $shift, 300, 'ATUTU', imagecolorallocate($image, 250, 245, 230));

        $band = imagecolorallocate($image, 15, 23, 42);
        imagefilledrectangle($image, 0, 500, $width, $height, $band);
        imagestring($image, 5, 32, 520, $caption, imagecolorallocate($image, 248, 250, 252));
        imagestring($image, 3, 32, 552, $stamp, imagecolorallocate($image, 148, 163, 184));

        return $this->encodeJpeg($image);
    }

    private function encodeJpeg(\GdImage $image): string
    {
        ob_start();
        imagejpeg($image, null, 82);
        $data = (string) ob_get_clean();
        imagedestroy($image);

        return $data;
    }
}
