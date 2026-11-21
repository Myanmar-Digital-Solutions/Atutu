<?php

namespace App\Modules\Devices\Services;

use App\Modules\Devices\Models\Device;
use App\Modules\Devices\Models\DeviceEvent;
use App\Modules\Devices\Models\DeviceLocation;
use App\Modules\Users\Models\User;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class DeviceTracker
{
    /**
     * Registers or refreshes an install. Anonymous installs can never steal a
     * push token that belongs to a claimed device of another account.
     *
     * @param  array<string, mixed>  $attributes
     * @return array{0: Device, 1: bool}
     */
    public function install(array $attributes, Request $request): array
    {
        $installId = (string) $attributes['install_id'];
        $device = Device::query()->where('install_id', $installId)->first();
        $requestUser = $request->user('sanctum');
        $isOwner = $device !== null
            && $requestUser !== null
            && $device->user_id === $requestUser->id;

        $payload = $this->payload($attributes);

        if ($device === null) {
            try {
                $device = Device::query()->create($payload + [
                    'install_id' => $installId,
                    'uninstall_secret' => Str::random(48),
                    'first_seen_at' => now(),
                    'last_seen_at' => now(),
                    'ip_address' => $request->ip(),
                    'user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
                ]);
                $location = $this->captureInstall($device, $attributes, $request);
                $this->record($device, 'install', $this->snapshot($device, $location), $request);

                return [$device, true];
            } catch (UniqueConstraintViolationException) {
                $device = Device::query()->where('install_id', $installId)->firstOrFail();
            }
        }

        if (! $isOwner && $device->isClaimed()) {
            // A claimed install belongs to its account: strangers may only
            // refresh presence, never mutate its profile or push token.
            $device->forceFill([
                'last_seen_at' => now(),
                'ip_address' => $request->ip(),
                'user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
            ])->save();

            return [$device, false];
        }

        $wasUninstalled = $device->isUninstalled();

        $device->fill($payload);
        $device->forceFill([
            'last_seen_at' => now(),
            'uninstalled_at' => null,
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
        ])->save();

        if ($wasUninstalled) {
            $location = $this->captureInstall($device, $attributes, $request);
            $this->record($device, 'reinstall', $this->snapshot($device, $location), $request);
        }

        return [$device, false];
    }

    /**
     * Stores the coordinates an installer sends with the install request, so the
     * place the app was first set up stays in the history even once pings are pruned.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function captureInstall(Device $device, array $attributes, Request $request): ?DeviceLocation
    {
        if (! isset($attributes['latitude'], $attributes['longitude'])) {
            return null;
        }

        return DeviceLocation::query()->create([
            'device_id' => $device->id,
            'user_id' => $device->user_id,
            'screen' => 'install',
            'latitude' => $attributes['latitude'],
            'longitude' => $attributes['longitude'],
            'accuracy' => $attributes['accuracy'] ?? null,
            'ip_address' => $request->ip(),
            'captured_at' => now(),
            'created_at' => now(),
        ]);
    }

    /**
     * The immutable device profile captured at the moment an event happened.
     *
     * @return array<string, mixed>
     */
    public function snapshot(Device $device, ?DeviceLocation $location = null): array
    {
        $snapshot = [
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

        if ($location !== null) {
            $snapshot['latitude'] = $location->latitude;
            $snapshot['longitude'] = $location->longitude;
            $snapshot['accuracy'] = $location->accuracy;
        }

        return array_filter($snapshot, fn ($value) => $value !== null && $value !== '');
    }

    public function claim(Device $device, User $user, ?Request $request = null): Device
    {
        if ($device->user_id !== null && $device->user_id !== $user->id) {
            abort(409, 'This install is already linked to another account.');
        }

        $wasUninstalled = $device->isUninstalled();

        $device->forceFill([
            'user_id' => $user->id,
            'last_login_at' => now(),
            'last_seen_at' => now(),
            'uninstalled_at' => null,
        ])->save();

        $this->record($device, $wasUninstalled ? 'reinstall' : 'login', $this->snapshot($device), $request);

        return $device;
    }

    /**
     * Detaches an install from its account when the owner removes it themselves.
     */
    public function unclaim(Device $device, Request $request): void
    {
        $this->record($device, 'unclaim', $this->snapshot($device), $request);

        $device->forceFill([
            'user_id' => null,
            'push_token' => null,
            'uninstalled_at' => now(),
        ])->save();
    }

    /**
     * Binds an install to the account that just completed OTP verification.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function claimForLogin(
        User $user,
        string $installId,
        array $attributes,
        Request $request,
    ): ?Device {
        $device = Device::query()->where('install_id', $installId)->first();

        if ($device === null) {
            [$device] = $this->install(array_merge($attributes, [
                'install_id' => $installId,
            ]), $request);
        } elseif ($device->user_id !== null && $device->user_id !== $user->id) {
            // Never let a login steal an install that is already tied to another account.
            Log::warning('Refused to attach an install owned by another account.', [
                'install_id' => $installId,
                'device_user_id' => $device->user_id,
                'login_user_id' => $user->id,
            ]);

            return null;
        }

        return $this->claim($device, $user, $request);
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    public function record(
        Device $device,
        string $name,
        array $properties = [],
        ?Request $request = null,
        ?Carbon $occurredAt = null,
    ): DeviceEvent {
        $occurredAt ??= now();

        return DeviceEvent::query()->create([
            'device_id' => $device->id,
            'user_id' => $device->user_id,
            'name' => $name,
            'properties' => $properties === [] ? null : $properties,
            'ip_address' => $request?->ip(),
            'occurred_at' => $occurredAt,
            'created_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function payload(array $attributes): array
    {
        $keys = [
            'platform',
            'device_name',
            'device_model',
            'manufacturer',
            'os_version',
            'app_version',
            'app_build',
            'locale',
            'timezone',
            'is_tablet',
            'push_token',
        ];

        $payload = [];

        foreach ($keys as $key) {
            if (array_key_exists($key, $attributes) && $attributes[$key] !== null) {
                $payload[$key] = $attributes[$key];
            }
        }

        return $payload;
    }
}
