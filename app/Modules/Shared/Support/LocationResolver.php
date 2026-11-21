<?php

namespace App\Modules\Shared\Support;

use App\Modules\Devices\Models\DeviceLocation;
use App\Modules\Users\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class LocationResolver
{
    public function __construct(private readonly GeoService $geo) {}

    /**
     * Resolve the location for an incoming request:
     * explicit coordinates > saved profile > recent device ping > config default.
     */
    public function resolve(Request $request): LocationContext
    {
        $user = $this->userFrom($request);
        $fromUser = $user instanceof User ? $this->forUser($user) : null;
        $requestedCity = $this->normalizeCity($request->input('city'));

        [$latitude, $longitude] = $this->coordinates(
            $request->input('latitude') ?? $request->input('lat'),
            $request->input('longitude') ?? $request->input('lng'),
        );

        if ($latitude !== null && $longitude !== null) {
            return new LocationContext(
                $latitude,
                $longitude,
                $requestedCity ?? $this->cityForCoordinates($latitude, $longitude) ?? $fromUser?->city,
                LocationContext::SOURCE_REQUEST,
            );
        }

        if ($fromUser !== null && $fromUser->hasCoordinates()) {
            return new LocationContext(
                $fromUser->latitude,
                $fromUser->longitude,
                $requestedCity ?? $fromUser->city,
                $fromUser->source,
            );
        }

        if ($requestedCity !== null) {
            return new LocationContext(
                $fromUser?->latitude,
                $fromUser?->longitude,
                $requestedCity,
                LocationContext::SOURCE_REQUEST,
            );
        }

        if ($fromUser !== null && $fromUser->city !== null) {
            return $fromUser;
        }

        return new LocationContext(
            (float) config('geo.default.latitude'),
            (float) config('geo.default.longitude'),
            (string) config('geo.default.city'),
            LocationContext::SOURCE_DEFAULT,
        );
    }

    /**
     * Location a user carries outside a request context (queues, services).
     * Never falls back to the configured default.
     */
    public function forUser(User $user): LocationContext
    {
        $city = $this->normalizeCity($user->location_city) ?? $this->cityFromText($user->location);

        if (is_numeric($user->location_lat) && is_numeric($user->location_lng)) {
            $latitude = (float) $user->location_lat;
            $longitude = (float) $user->location_lng;

            return new LocationContext(
                $latitude,
                $longitude,
                $city ?? $this->cityForCoordinates($latitude, $longitude),
                LocationContext::SOURCE_PROFILE,
            );
        }

        $ping = $this->latestPing($user);

        if ($ping !== null) {
            $latitude = (float) $ping->latitude;
            $longitude = (float) $ping->longitude;

            return new LocationContext(
                $latitude,
                $longitude,
                $city ?? $this->cityForCoordinates($latitude, $longitude),
                LocationContext::SOURCE_DEVICE,
            );
        }

        if ($city !== null) {
            return new LocationContext(null, null, $city, LocationContext::SOURCE_PROFILE);
        }

        return new LocationContext;
    }

    /**
     * City for a user without touching the request. Used for targeting such as
     * Ads, where only a coarse city is needed.
     */
    public function cityForUser(User $user): ?string
    {
        return $this->normalizeCity($user->location_city) ?? $this->cityFromText($user->location);
    }

    public function normalizeCity(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        if ($value === '') {
            return null;
        }

        foreach (array_keys((array) config('geo.cities', [])) as $city) {
            if (strcasecmp($city, $value) === 0) {
                return $city;
            }
        }

        return $this->cityFromText($value);
    }

    private function cityFromText(?string $text): ?string
    {
        $text = trim((string) $text);

        if ($text === '') {
            return null;
        }

        foreach (array_keys((array) config('geo.cities', [])) as $city) {
            if (Str::contains(Str::lower($text), Str::lower($city))) {
                return $city;
            }
        }

        return null;
    }

    private function cityForCoordinates(float $latitude, float $longitude): ?string
    {
        $maxDistance = (float) config('geo.city_match_radius_km', 100);
        $nearest = null;
        $nearestDistance = null;

        foreach ((array) config('geo.cities', []) as $city => $coords) {
            $distance = $this->geo->distanceKm(
                $latitude,
                $longitude,
                (float) $coords['latitude'],
                (float) $coords['longitude'],
            );

            if ($nearestDistance === null || $distance < $nearestDistance) {
                $nearest = (string) $city;
                $nearestDistance = $distance;
            }
        }

        if ($nearestDistance === null || $nearestDistance > $maxDistance) {
            return null;
        }

        return $nearest;
    }

    /**
     * @return array{0: ?float, 1: ?float}
     */
    private function coordinates(mixed $latitude, mixed $longitude): array
    {
        if (! is_numeric($latitude) || ! is_numeric($longitude)) {
            return [null, null];
        }

        $latitude = (float) $latitude;
        $longitude = (float) $longitude;

        if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
            return [null, null];
        }

        return [$latitude, $longitude];
    }

    private function latestPing(User $user): ?DeviceLocation
    {
        $maxAge = (int) config('geo.device_ping.max_age_minutes', 120);
        $maxAccuracy = config('geo.device_ping.max_accuracy_m');

        return DeviceLocation::query()
            ->where('user_id', $user->id)
            ->where('captured_at', '>=', now()->subMinutes($maxAge))
            ->when($maxAccuracy !== null, fn ($query) => $query->where(
                fn ($inner) => $inner->whereNull('accuracy')->orWhere('accuracy', '<=', $maxAccuracy),
            ))
            ->latest('captured_at')
            ->first();
    }

    private function userFrom(Request $request): ?User
    {
        $user = $request->user();

        if ($user instanceof User) {
            return $user;
        }

        $user = $request->user('sanctum');

        return $user instanceof User ? $user : null;
    }
}
