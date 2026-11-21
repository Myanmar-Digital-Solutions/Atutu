<?php

namespace Database\Seeders;

use App\Modules\Devices\Models\Device;
use App\Modules\Devices\Models\DeviceEvent;
use App\Modules\Devices\Models\DeviceLocation;
use App\Modules\Users\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Demo installs so the admin device and location screens have history to show.
 *
 * Every install is written through the same shape the mobile app sends, so
 * install coordinates land in device_locations exactly as the API would put
 * them there.
 */
class DeviceSeeder extends Seeder
{
    private const YANGON = [16.8409, 96.1735];
    private const MANDALAY = [21.9749, 96.0835];

    public function run(): void
    {
        $aung = User::query()->byPhone('+959100000001')->first();
        $su = User::query()->byPhone('+959100000002')->first();

        $installs = [
            [
                'install_id' => 'demo-aung-pixel-8',
                'user' => $aung,
                'platform' => 'android',
                'device_name' => 'Aung\'s Pixel 8',
                'device_model' => 'Pixel 8',
                'manufacturer' => 'Google',
                'os_version' => 'Android 15',
                'app_version' => '1.4.0',
                'app_build' => '1402',
                'locale' => 'my_MM',
                'timezone' => 'Asia/Yangon',
                'is_tablet' => false,
                'installed_days_ago' => 26,
                'home' => self::YANGON,
                'walk' => [[16.8409, 96.1735], [16.8431, 96.1779], [16.8502, 96.1826], [16.8614, 96.1899]],
                'uninstalled' => false,
            ],
            [
                'install_id' => 'demo-su-iphone-15',
                'user' => $su,
                'platform' => 'ios',
                'device_name' => 'Su\'s iPhone 15',
                'device_model' => 'iPhone 15',
                'manufacturer' => 'Apple',
                'os_version' => 'iOS 18.2',
                'app_version' => '1.4.0',
                'app_build' => '1402',
                'locale' => 'my_MM',
                'timezone' => 'Asia/Yangon',
                'is_tablet' => false,
                'installed_days_ago' => 12,
                'home' => self::MANDALAY,
                'walk' => [[21.9749, 96.0835], [21.9702, 96.0798], [21.9641, 96.0845]],
                'uninstalled' => false,
            ],
            [
                'install_id' => 'demo-tablet-anon',
                'user' => null,
                'platform' => 'android',
                'device_name' => 'Galaxy Tab S9',
                'device_model' => 'SM-X710',
                'manufacturer' => 'Samsung',
                'os_version' => 'Android 14',
                'app_version' => '1.3.2',
                'app_build' => '1328',
                'locale' => 'en_US',
                'timezone' => 'Asia/Yangon',
                'is_tablet' => true,
                'installed_days_ago' => 4,
                'home' => self::YANGON,
                'walk' => [[16.8711, 96.1969]],
                'uninstalled' => false,
            ],
            [
                'install_id' => 'demo-churned-web',
                'user' => $aung,
                'platform' => 'web',
                'device_name' => 'Chrome on Windows',
                'device_model' => null,
                'manufacturer' => null,
                'os_version' => 'Windows 11',
                'app_version' => '1.3.0',
                'app_build' => '1300',
                'locale' => 'my_MM',
                'timezone' => 'Asia/Yangon',
                'is_tablet' => false,
                'installed_days_ago' => 9,
                'home' => self::YANGON,
                'walk' => [[16.8802, 96.2114]],
                'uninstalled' => true,
            ],
        ];

        foreach ($installs as $install) {
            $this->seedInstall($install);
        }
    }

    /**
     * @param  array<string, mixed>  $install
     */
    private function seedInstall(array $install): void
    {
        $installedAt = Carbon::now()->subDays((int) $install['installed_days_ago'])->subMinutes(37);
        $user = $install['user'];
        $lastSeen = $install['uninstalled']
            ? $installedAt->copy()->addDays(2)
            : Carbon::now()->subMinutes(random_int(2, 180));

        $device = Device::query()->updateOrCreate(
            ['install_id' => $install['install_id']],
            [
                'user_id' => $install['uninstalled'] ? null : $user?->id,
                'platform' => $install['platform'],
                'device_name' => $install['device_name'],
                'device_model' => $install['device_model'],
                'manufacturer' => $install['manufacturer'],
                'os_version' => $install['os_version'],
                'app_version' => $install['app_version'],
                'app_build' => $install['app_build'],
                'locale' => $install['locale'],
                'timezone' => $install['timezone'],
                'is_tablet' => $install['is_tablet'],
                'push_token' => $install['uninstalled'] ? null : Str::random(40),
                'ip_address' => '127.0.0.1',
                'user_agent' => 'AtutuDemo/1.0 (seeded install)',
                'uninstall_secret' => Str::random(48),
                'first_seen_at' => $installedAt,
                'last_seen_at' => $lastSeen,
                'last_login_at' => $user === null ? null : $installedAt->copy()->addMinutes(2),
                'uninstalled_at' => $install['uninstalled'] ? $lastSeen : null,
            ],
        );

        $device->events()->delete();
        $device->locations()->delete();

        $profile = [
            'platform' => $device->platform,
            'device_name' => $device->device_name,
            'device_model' => $device->device_model,
            'manufacturer' => $device->manufacturer,
            'os_version' => $device->os_version,
            'app_version' => $device->app_version,
            'app_build' => $device->app_build,
            'locale' => $device->locale,
            'timezone' => $device->timezone,
            'is_tablet' => $device->is_tablet,
        ];

        $this->event($device, $user?->id, 'install', $profile + [
            'latitude' => $install['home'][0],
            'longitude' => $install['home'][1],
            'accuracy' => 18.0,
        ], $installedAt);

        $this->location($device, $user?->id, 'install', $install['home'], 18.0, $installedAt);

        if ($user !== null) {
            $this->event($device, $user->id, 'login', $profile, $installedAt->copy()->addMinutes(2));
        }

        $walk = (array) $install['walk'];
        $steps = max(1, count($walk));

        foreach ($walk as $index => $point) {
            $capturedAt = Carbon::now()
                ->subHours(($steps - $index) * 5)
                ->addMinutes($index * 7);

            if ($capturedAt->lessThan($installedAt)) {
                $capturedAt = $installedAt->copy()->addMinutes(10 + $index * 7);
            }

            $this->location($device, $user?->id, 'home', $point, 12.0 + $index, $capturedAt);
        }

        if ($install['uninstalled']) {
            $this->event($device, $user?->id, 'uninstall', $profile, $lastSeen);
        }
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private function event(Device $device, ?int $userId, string $name, array $properties, Carbon $at): void
    {
        DeviceEvent::query()->create([
            'device_id' => $device->id,
            'user_id' => $userId ?? $device->user_id,
            'name' => $name,
            'properties' => $properties,
            'ip_address' => '127.0.0.1',
            'occurred_at' => $at,
            'created_at' => $at,
        ]);
    }

    /**
     * @param  array{0: float, 1: float}  $point
     */
    private function location(Device $device, ?int $userId, string $screen, array $point, float $accuracy, Carbon $at): void
    {
        DeviceLocation::query()->create([
            'device_id' => $device->id,
            'user_id' => $userId ?? $device->user_id,
            'screen' => $screen,
            'latitude' => $point[0],
            'longitude' => $point[1],
            'accuracy' => $accuracy,
            'ip_address' => '127.0.0.1',
            'captured_at' => $at,
            'created_at' => $at,
        ]);
    }
}
