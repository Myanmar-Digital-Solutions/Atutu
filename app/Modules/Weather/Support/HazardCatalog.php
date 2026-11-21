<?php

namespace App\Modules\Weather\Support;

/**
 * The hazard vocabulary shared by the feeds, the admin panel and the mini app.
 *
 * Icons resolve through the launcher icon set and the member app's own icon
 * map, so a new hazard needs an entry here plus matching artwork in both.
 */
final class HazardCatalog
{
    public const EARTHQUAKE = 'earthquake';
    public const TSUNAMI = 'tsunami';
    public const VOLCANO = 'volcano';
    public const CYCLONE = 'cyclone';
    public const FLOOD = 'flood';
    public const LANDSLIDE = 'landslide';
    public const RAIN = 'rain';
    public const WIND = 'wind';
    public const STORM = 'storm';
    public const HEAT = 'heat';
    public const COLD = 'cold';
    public const AIR = 'air';
    public const DROUGHT = 'drought';

    /**
     * @var array<string, array<string, mixed>>
     */
    private const HAZARDS = [
        self::EARTHQUAKE => [
            'label' => 'Earthquake',
            'label_myanmar' => 'ငလျင်',
            'icon' => 'earthquake',
            'weight' => 10,
        ],
        self::TSUNAMI => [
            'label' => 'Tsunami',
            'label_myanmar' => 'ဆူနာမီလှိုင်း',
            'icon' => 'tsunami',
            'weight' => 20,
        ],
        self::VOLCANO => [
            'label' => 'Volcanic activity',
            'label_myanmar' => 'မီးတောင်ပေါက်',
            'icon' => 'volcano',
            'weight' => 15,
        ],
        self::CYCLONE => [
            'label' => 'Cyclone',
            'label_myanmar' => 'မုန်တိုင်း',
            'icon' => 'cyclone',
            'weight' => 30,
        ],
        self::FLOOD => [
            'label' => 'Flood',
            'label_myanmar' => 'ရေကြီး',
            'icon' => 'flood',
            'weight' => 40,
        ],
        self::LANDSLIDE => [
            'label' => 'Landslide risk',
            'label_myanmar' => 'မြေပြစ်ကျဆင်းမှု',
            'icon' => 'landslide',
            'weight' => 45,
        ],
        self::RAIN => [
            'label' => 'Heavy rain',
            'label_myanmar' => 'မိုးသည်းထန်',
            'icon' => 'droplet',
            'weight' => 50,
        ],
        self::WIND => [
            'label' => 'Strong wind',
            'label_myanmar' => 'လေပြင်း',
            'icon' => 'cyclone',
            'weight' => 60,
        ],
        self::STORM => [
            'label' => 'Thunderstorm',
            'label_myanmar' => 'လျှပ်ပြက်မိုးသည်း',
            'icon' => 'bolt',
            'weight' => 70,
        ],
        self::HEAT => [
            'label' => 'Extreme heat',
            'label_myanmar' => 'အလွန်အပူမြင့်',
            'icon' => 'sun',
            'weight' => 80,
        ],
        self::COLD => [
            'label' => 'Cold snap',
            'label_myanmar' => 'အလွန်အေးခဲ',
            'icon' => 'thermostat',
            'weight' => 90,
        ],
        self::DROUGHT => [
            'label' => 'Drought',
            'label_myanmar' => 'မိုးခေါင်',
            'icon' => 'sun',
            'weight' => 85,
        ],
        self::AIR => [
            'label' => 'Air quality',
            'label_myanmar' => 'လေထုအရည်အသွေး',
            'icon' => 'air',
            'weight' => 100,
        ],
    ];

    public static function has(string $hazard): bool
    {
        return isset(self::HAZARDS[$hazard]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function get(string $hazard): array
    {
        return self::HAZARDS[$hazard] ?? [
            'label' => humanize($hazard),
            'label_myanmar' => '',
            'icon' => 'warning',
            'weight' => 990,
        ];
    }

    public static function label(string $hazard): string
    {
        return (string) self::get($hazard)['label'];
    }

    public static function labelMyanmar(string $hazard): string
    {
        return (string) self::get($hazard)['label_myanmar'];
    }

    /**
     * @return list<array{key: string, label: string, label_myanmar: string, icon: string}>
     */
    public static function list(): array
    {
        $out = [];

        foreach (self::HAZARDS as $key => $hazard) {
            $out[] = [
                'key' => $key,
                'label' => $hazard['label'],
                'label_myanmar' => $hazard['label_myanmar'],
                'icon' => $hazard['icon'],
            ];
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::HAZARDS);
    }

    /**
     * @return array<string, array{label: string, label_myanmar: string, icon: string, weight: int}>
     */
    public static function all(): array
    {
        return self::HAZARDS;
    }

    /**
     * Ordering weight for a hazard, falling back to the alphabetical tail.
     */
    public static function weight(string $hazard): int
    {
        return (int) (self::get($hazard)['weight'] ?? 990);
    }

    private static function humanize(string $key): string
    {
        return ucwords(str_replace(['-', '_'], ' ', $key));
    }
}
