<?php

namespace App\Modules\Taxi\Services;

use App\Modules\Settings\Services\SettingsRepository;
use App\Modules\Wallet\Support\Money;

/**
 * Platform-wide taxi pricing rules stored in the settings table.
 *
 * Stored keys live under `taxi.*` and are applied to `atutu.taxi.*`
 * configuration at boot, so every existing config() reader picks them up
 * without a code path change.
 */
class TaxiPlatformSettings
{
    public const PREFIX = 'taxi.';

    public function __construct(private readonly SettingsRepository $settings) {}

    /**
     * @return array<string, array{title: string, description: string, fields: array<string, array<string, mixed>>}>
     */
    public static function sections(): array
    {
        return [
            'Rates & rounding' => [
                'title' => 'Rates & rounding',
                'description' => 'How estimates are built before per-vehicle rates and surcharges.',
                'fields' => [
                    'road_factor' => [
                        'label' => 'Road distance factor',
                        'type' => 'number',
                        'decimal' => true,
                        'step' => '0.05',
                        'rules' => ['required', 'numeric', 'min:1', 'max:3'],
                        'help' => 'Multiplies straight-line kilometres into an estimated road distance.',
                    ],
                    'average_speed_kmh' => [
                        'label' => 'Average speed (km/h)',
                        'type' => 'number',
                        'decimal' => true,
                        'step' => '0.5',
                        'rules' => ['required', 'numeric', 'min:5', 'max:120'],
                        'help' => 'Used to estimate trip minutes and the rider ETA.',
                    ],
                    'rounding_step' => [
                        'label' => 'Rounding step',
                        'type' => 'number',
                        'rules' => ['required', 'integer', 'min:1', 'max:10000'],
                        'help' => 'Fares are rounded up to this amount, e.g. 50 '
                            .Money::label((string) config('atutu.taxi.currency', 'MMK')).'.',
                    ],
                    'fare_range_bps' => [
                        'label' => 'Estimate range (± basis points)',
                        'type' => 'number',
                        'rules' => ['required', 'integer', 'min:0', 'max:10000'],
                        'help' => 'Metered quotes show a range. 1200 = ±12%.',
                    ],
                    'platform_fee_bps' => [
                        'label' => 'Default commission (basis points)',
                        'type' => 'number',
                        'rules' => ['required', 'integer', 'min:0', 'max:10000'],
                        'help' => 'Used when a vehicle type leaves commission blank. 1500 = 15%.',
                    ],
                ],
            ],
            'Surge' => [
                'title' => 'Surge pricing',
                'description' => 'Demand (open requests) over supply (available drivers) around the pickup.',
                'fields' => [
                    'surge_enabled' => [
                        'label' => 'Enable surge pricing',
                        'type' => 'boolean',
                    ],
                    'surge_radius_km' => [
                        'label' => 'Surge radius (km)',
                        'type' => 'number',
                        'decimal' => true,
                        'step' => '0.5',
                        'rules' => ['required', 'numeric', 'min:0.5', 'max:50'],
                    ],
                    'surge_min_multiplier' => [
                        'label' => 'Minimum multiplier',
                        'type' => 'number',
                        'decimal' => true,
                        'step' => '0.05',
                        'rules' => ['required', 'numeric', 'min:1', 'max:5'],
                    ],
                    'surge_max_multiplier' => [
                        'label' => 'Maximum multiplier',
                        'type' => 'number',
                        'decimal' => true,
                        'step' => '0.05',
                        'rules' => ['required', 'numeric', 'min:1', 'max:5'],
                    ],
                ],
            ],
            'Time surcharges' => [
                'title' => 'Night, peak and weather surcharges',
                'description' => 'Applied to the fare portion and rounded up to the fare step.',
                'fields' => [
                    'night.enabled' => [
                        'label' => 'Enable night surcharge',
                        'type' => 'boolean',
                    ],
                    'night.starts_at' => [
                        'label' => 'Night starts',
                        'type' => 'time',
                        'rules' => ['required', 'date_format:H:i'],
                    ],
                    'night.ends_at' => [
                        'label' => 'Night ends',
                        'type' => 'time',
                        'rules' => ['required', 'date_format:H:i'],
                    ],
                    'night.surcharge_bps' => [
                        'label' => 'Night surcharge (basis points)',
                        'type' => 'number',
                        'rules' => ['required', 'integer', 'min:0', 'max:10000'],
                        'help' => 'Default when a vehicle type leaves night surcharge blank. 1000 = 10%.',
                    ],
                    'weather_surcharge_bps' => [
                        'label' => 'Weather surcharge (basis points)',
                        'type' => 'number',
                        'rules' => ['required', 'integer', 'min:0', 'max:10000'],
                        'help' => 'Monsoon operations switch. 0 disables it.',
                    ],
                    'peak.enabled' => [
                        'label' => 'Enable peak-hour surcharge',
                        'type' => 'boolean',
                    ],
                    'peak.starts_at' => [
                        'label' => 'Peak starts',
                        'type' => 'time',
                        'rules' => ['required', 'date_format:H:i'],
                    ],
                    'peak.ends_at' => [
                        'label' => 'Peak ends',
                        'type' => 'time',
                        'rules' => ['required', 'date_format:H:i'],
                    ],
                    'peak.surcharge_bps' => [
                        'label' => 'Peak surcharge (basis points)',
                        'type' => 'number',
                        'rules' => ['required', 'integer', 'min:0', 'max:10000'],
                        'help' => 'Vehicle types can override this rate.',
                    ],
                ],
            ],
            'Waiting & cancellation' => [
                'title' => 'Waiting and cancellation',
                'description' => 'Protects riders from early fees while keeping drivers compensated.',
                'fields' => [
                    'waiting_grace_minutes' => [
                        'label' => 'Free waiting (minutes)',
                        'type' => 'number',
                        'rules' => ['required', 'integer', 'min:0', 'max:60'],
                    ],
                    'cancellation_grace_seconds' => [
                        'label' => 'Cancellation grace (seconds)',
                        'type' => 'number',
                        'rules' => ['required', 'integer', 'min:0', 'max:3600'],
                    ],
                    'cancellation_driver_share_bps' => [
                        'label' => 'Driver share of cancellation fee (bps)',
                        'type' => 'number',
                        'rules' => ['required', 'integer', 'min:0', 'max:10000'],
                        'help' => '7000 = 70% to the driver, the rest to the platform.',
                    ],
                    'no_show_grace_minutes' => [
                        'label' => 'No-show wait (minutes)',
                        'type' => 'number',
                        'rules' => ['required', 'integer', 'min:0', 'max:120'],
                    ],
                ],
            ],
            'Negotiation' => [
                'title' => 'Fare negotiation',
                'description' => 'Bounds for rider offers and driver counter-offers.',
                'fields' => [
                    'negotiation.min_ratio' => [
                        'label' => 'Minimum offer ratio',
                        'type' => 'number',
                        'decimal' => true,
                        'step' => '0.05',
                        'rules' => ['required', 'numeric', 'min:0.1', 'max:1'],
                        'help' => 'Relative to the metered reference fare. 0.6 = 40% below.',
                    ],
                    'negotiation.max_multiplier' => [
                        'label' => 'Maximum offer multiplier',
                        'type' => 'number',
                        'decimal' => true,
                        'step' => '0.05',
                        'rules' => ['required', 'numeric', 'min:1', 'max:5'],
                    ],
                    'negotiation.counter_multiplier' => [
                        'label' => 'Maximum counter multiplier',
                        'type' => 'number',
                        'decimal' => true,
                        'step' => '0.05',
                        'rules' => ['required', 'numeric', 'min:1', 'max:5'],
                    ],
                    'negotiation.counter_ttl_seconds' => [
                        'label' => 'Counter-offer TTL (seconds)',
                        'type' => 'number',
                        'rules' => ['required', 'integer', 'min:15', 'max:600'],
                    ],
                ],
            ],
            'Dispatch' => [
                'title' => 'Quotes and dispatch',
                'description' => 'How long quotes, searches and driver offers stay alive.',
                'fields' => [
                    'quote_ttl_seconds' => [
                        'label' => 'Quote validity (seconds)',
                        'type' => 'number',
                        'rules' => ['required', 'integer', 'min:30', 'max:1800'],
                    ],
                    'search_ttl_seconds' => [
                        'label' => 'Driver search time (seconds)',
                        'type' => 'number',
                        'rules' => ['required', 'integer', 'min:30', 'max:1800'],
                    ],
                    'offer_ttl_seconds' => [
                        'label' => 'Driver offer TTL (seconds)',
                        'type' => 'number',
                        'rules' => ['required', 'integer', 'min:5', 'max:300'],
                    ],
                    'offer_radius_km' => [
                        'label' => 'Offer radius (km)',
                        'type' => 'number',
                        'decimal' => true,
                        'step' => '0.5',
                        'rules' => ['required', 'numeric', 'min:0.5', 'max:50'],
                    ],
                    'max_offers' => [
                        'label' => 'Offers per ride',
                        'type' => 'number',
                        'rules' => ['required', 'integer', 'min:1', 'max:50'],
                    ],
                    'driver_location_ttl_minutes' => [
                        'label' => 'Driver location freshness (minutes)',
                        'type' => 'number',
                        'rules' => ['required', 'integer', 'min:1', 'max:120'],
                    ],
                ],
            ],
            'Scheduling & extras' => [
                'title' => 'Scheduling, stops and extras',
                'description' => 'Limits for scheduled rides, waypoints and trip extras.',
                'fields' => [
                    'scheduled.min_lead_minutes' => [
                        'label' => 'Minimum schedule lead (minutes)',
                        'type' => 'number',
                        'rules' => ['required', 'integer', 'min:0', 'max:1440'],
                    ],
                    'scheduled.max_days' => [
                        'label' => 'Schedule up to (days)',
                        'type' => 'number',
                        'rules' => ['required', 'integer', 'min:1', 'max:30'],
                    ],
                    'scheduled.dispatch_lead_minutes' => [
                        'label' => 'Dispatch lead (minutes)',
                        'type' => 'number',
                        'rules' => ['required', 'integer', 'min:1', 'max:120'],
                    ],
                    'stops.max' => [
                        'label' => 'Maximum stops per trip',
                        'type' => 'number',
                        'rules' => ['required', 'integer', 'min:0', 'max:10'],
                    ],
                    'require_payment_reference' => [
                        'label' => 'Require mobile money reference',
                        'type' => 'boolean',
                    ],
                    'extras.max_tip' => [
                        'label' => 'Maximum tip',
                        'type' => 'number',
                        'rules' => ['required', 'integer', 'min:0', 'max:10000000'],
                    ],
                    'extras.max_toll_fee' => [
                        'label' => 'Maximum toll fee',
                        'type' => 'number',
                        'rules' => ['required', 'integer', 'min:0', 'max:10000000'],
                    ],
                    'extras.max_parking_fee' => [
                        'label' => 'Maximum parking fee',
                        'type' => 'number',
                        'rules' => ['required', 'integer', 'min:0', 'max:10000000'],
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function fields(): array
    {
        $fields = [];

        foreach (self::sections() as $section) {
            foreach ($section['fields'] as $key => $field) {
                $fields[$key] = $field;
            }
        }

        return $fields;
    }

    /**
     * @return array<string, mixed> Stored value when present, config default otherwise.
     */
    public function values(): array
    {
        $values = [];

        foreach (self::fields() as $key => $field) {
            $values[$key] = $this->settings->get(
                self::PREFIX.$key,
                config('atutu.taxi.'.$key),
            );
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<string> Keys that were written.
     */
    public function save(array $input): array
    {
        $payload = [];

        foreach (self::fields() as $key => $field) {
            if (! array_key_exists($key, $input)) {
                if (($field['type'] ?? 'text') === 'boolean') {
                    $payload[self::PREFIX.$key] = false;
                }

                continue;
            }

            $payload[self::PREFIX.$key] = $this->cast($field, $input[$key]);
        }

        $this->settings->setMany($payload, 'taxi');

        return array_keys($payload);
    }

    /**
     * Override runtime configuration with saved values. Called once during
     * boot, after the generic settings configurator.
     */
    public function apply(): void
    {
        $stored = $this->settings->all();

        foreach (self::fields() as $key => $field) {
            $storageKey = self::PREFIX.$key;

            if (! array_key_exists($storageKey, $stored)) {
                continue;
            }

            config(['atutu.taxi.'.$key => $this->cast($field, $stored[$storageKey])]);
        }
    }

    private function cast(array $field, mixed $value): mixed
    {
        return match ($field['type'] ?? 'text') {
            'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'number' => ($field['decimal'] ?? false) ? (float) $value : (int) $value,
            default => is_string($value) ? trim($value) : $value,
        };
    }
}
