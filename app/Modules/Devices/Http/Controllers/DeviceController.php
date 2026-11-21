<?php

namespace App\Modules\Devices\Http\Controllers;

use App\Modules\Devices\Http\Resources\DeviceResource;
use App\Modules\Devices\Models\Device;
use App\Modules\Devices\Models\DeviceLocation;
use App\Modules\Devices\Services\DeviceTracker;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\TripAlerts\Services\TripAlertService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class DeviceController extends Controller
{
    public function install(Request $request, DeviceTracker $tracker): JsonResponse
    {
        $validated = $request->validate([
            'install_id' => ['required', 'string', 'min:8', 'max:64', 'regex:/^[A-Za-z0-9._:-]+$/'],
            'platform' => ['required', Rule::in(['android', 'ios', 'web'])],
            'device_name' => ['nullable', 'string', 'max:120'],
            'device_model' => ['nullable', 'string', 'max:120'],
            'manufacturer' => ['nullable', 'string', 'max:120'],
            'os_version' => ['nullable', 'string', 'max:60'],
            'app_version' => ['nullable', 'string', 'max:40'],
            'app_build' => ['nullable', 'string', 'max:40'],
            'locale' => ['nullable', 'string', 'max:20'],
            'timezone' => ['nullable', 'string', 'max:64'],
            'is_tablet' => ['nullable', 'boolean'],
            'push_token' => ['nullable', 'string', 'max:512'],
            'latitude' => ['nullable', 'required_with:longitude', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'required_with:latitude', 'numeric', 'between:-180,180'],
            'accuracy' => ['nullable', 'numeric', 'min:0', 'max:100000'],
        ]);

        [$device, $created] = $tracker->install($validated, $request);

        $user = $request->user('sanctum');
        $includeSecret = $created
            || ($user !== null && $device->user_id === $user->id);

        $resource = new DeviceResource($device);

        if ($includeSecret) {
            $resource->withSecret();
        }

        return response()->json(
            $resource->resolve($request),
            $created ? 201 : 200,
        );
    }

    public function claim(
        Request $request,
        DeviceTracker $tracker,
        AuditLogger $audit,
    ): JsonResponse {
        $validated = $request->validate([
            'install_id' => ['required', 'string', 'max:64'],
        ]);

        $device = Device::query()
            ->where('install_id', $validated['install_id'])
            ->firstOrFail();

        $user = $request->user();
        $tracker->claim($device, $user, $request);

        $audit->log('device.claimed', $user, $device, [
            'platform' => $device->platform,
        ]);

        return response()->json(
            (new DeviceResource($device->refresh()))->withSecret()->resolve($request),
        );
    }

    public function heartbeat(Request $request, DeviceTracker $tracker): JsonResponse
    {
        $validated = $request->validate([
            'install_id' => ['required', 'string', 'max:64'],
            'app_version' => ['nullable', 'string', 'max:40'],
            'app_build' => ['nullable', 'string', 'max:40'],
            'os_version' => ['nullable', 'string', 'max:60'],
            'push_token' => ['nullable', 'string', 'max:512'],
        ]);

        $user = $request->user();
        $device = Device::query()
            ->where('install_id', $validated['install_id'])
            ->first();

        if ($device === null) {
            abort(404);
        }

        if ($device->user_id !== null && $device->user_id !== $user->id) {
            abort(404);
        }

        if ($device->user_id === null) {
            $tracker->claim($device, $user, $request);
        }

        $updates = array_filter([
            'app_version' => $validated['app_version'] ?? null,
            'app_build' => $validated['app_build'] ?? null,
            'os_version' => $validated['os_version'] ?? null,
            'push_token' => $validated['push_token'] ?? null,
        ], fn ($value) => $value !== null);

        $tracked = ['app_version', 'app_build', 'os_version'];
        $changes = [];

        foreach ($tracked as $key) {
            if (isset($updates[$key]) && (string) $device->{$key} !== (string) $updates[$key]) {
                $changes[$key] = ['from' => $device->{$key}, 'to' => $updates[$key]];
            }
        }

        $device->fill($updates);

        $device->forceFill([
            'last_seen_at' => now(),
            'uninstalled_at' => null,
        ])->save();

        if ($changes !== []) {
            $tracker->record(
                $device,
                'app_updated',
                ['changes' => $changes] + $tracker->snapshot($device),
                $request,
            );
        }

        return response()->json((new DeviceResource($device))->resolve($request));
    }

    public function events(Request $request, DeviceTracker $tracker): JsonResponse
    {
        $max = max(1, (int) config('atutu.devices.event_batch_limit', 100));

        $validated = $request->validate([
            'install_id' => ['required', 'string', 'max:64'],
            'events' => ['required', 'array', 'min:1', 'max:'.$max],
            'events.*.name' => ['required', 'string', 'min:1', 'max:80'],
            'events.*.properties' => ['nullable', 'array'],
            'events.*.occurred_at' => ['nullable', 'date'],
        ]);

        $device = $request->user()->devices()
            ->where('install_id', $validated['install_id'])
            ->firstOrFail();

        $accepted = 0;
        $ceiling = now()->addMinutes(5);

        foreach ($validated['events'] as $event) {
            $occurredAt = isset($event['occurred_at'])
                ? Carbon::parse($event['occurred_at'])
                : now();

            if ($occurredAt->isAfter($ceiling)) {
                $occurredAt = now();
            }

            $tracker->record(
                $device,
                $event['name'],
                $event['properties'] ?? [],
                $request,
                $occurredAt,
            );

            $accepted++;
        }

        $device->forceFill(['last_seen_at' => now()])->save();

        return response()->json(['accepted' => $accepted]);
    }

    public function locations(Request $request, TripAlertService $tripAlerts): JsonResponse
    {
        $max = max(1, (int) config('atutu.devices.location_batch_limit', 50));

        $validated = $request->validate([
            'install_id' => ['required', 'string', 'max:64'],
            'locations' => ['required', 'array', 'min:1', 'max:'.$max],
            'locations.*.screen' => ['nullable', 'string', 'max:80'],
            'locations.*.latitude' => ['required', 'numeric', 'between:-90,90'],
            'locations.*.longitude' => ['required', 'numeric', 'between:-180,180'],
            'locations.*.accuracy' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'locations.*.captured_at' => ['nullable', 'date'],
        ]);

        $device = $request->user()->devices()
            ->where('install_id', $validated['install_id'])
            ->firstOrFail();

        $ceiling = now()->addMinutes(5);
        $accepted = 0;
        $latest = null;

        foreach ($validated['locations'] as $location) {
            $capturedAt = isset($location['captured_at'])
                ? Carbon::parse($location['captured_at'])
                : now();

            if ($capturedAt->isAfter($ceiling)) {
                $capturedAt = now();
            }

            DeviceLocation::query()->create([
                'device_id' => $device->id,
                'user_id' => $device->user_id,
                'screen' => isset($location['screen'])
                    ? mb_substr(trim((string) $location['screen']), 0, 80)
                    : null,
                'latitude' => $location['latitude'],
                'longitude' => $location['longitude'],
                'accuracy' => $location['accuracy'] ?? null,
                'ip_address' => $request->ip(),
                'captured_at' => $capturedAt,
                'created_at' => now(),
            ]);

            $accuracy = $location['accuracy'] ?? null;

            if (($accuracy === null || (float) $accuracy <= 500)
                && ($latest === null || $capturedAt->greaterThan($latest[2]))) {
                $latest = [(float) $location['latitude'], (float) $location['longitude'], $capturedAt];
            }

            $accepted++;
        }

        $device->forceFill(['last_seen_at' => now()])->save();

        if ($latest !== null
            && $latest[2]->greaterThan(now()->subMinutes(10))
            && (bool) config('atutu.trip_alerts.enabled', true)) {
            $tripAlerts->observeLocation($request->user(), $latest[0], $latest[1]);
        }

        return response()->json(['accepted' => $accepted]);
    }

    public function index(Request $request): JsonResponse
    {
        $devices = $request->user()->devices()
            ->whereNull('uninstalled_at')
            ->withCount('events')
            ->orderByDesc('last_seen_at')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'data' => $devices
                ->map(fn (Device $device) => (new DeviceResource($device))->resolve($request))
                ->all(),
        ]);
    }

    public function destroy(Request $request, Device $device, DeviceTracker $tracker): Response
    {
        if ($device->user_id !== $request->user()->id) {
            abort(404);
        }

        $tracker->unclaim($device, $request);

        return response()->noContent();
    }

    public function uninstall(Request $request, DeviceTracker $tracker): Response
    {
        $validated = $request->validate([
            'install_id' => ['required', 'string', 'max:64'],
            'uninstall_secret' => ['required', 'string', 'max:64'],
        ]);

        $device = Device::query()
            ->where('install_id', $validated['install_id'])
            ->first();

        if ($device === null) {
            return response()->noContent();
        }

        if (! hash_equals($device->uninstall_secret, $validated['uninstall_secret'])) {
            abort(403, 'Invalid uninstall secret.');
        }

        if (! $device->isUninstalled()) {
            $tracker->record($device, 'uninstall', $tracker->snapshot($device), $request);

            $device->forceFill([
                'user_id' => null,
                'push_token' => null,
                'uninstalled_at' => now(),
            ])->save();
        }

        return response()->noContent();
    }
}
