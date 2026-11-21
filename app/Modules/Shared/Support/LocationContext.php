<?php

namespace App\Modules\Shared\Support;

final class LocationContext
{
    public const SOURCE_REQUEST = 'request';

    public const SOURCE_PROFILE = 'profile';

    public const SOURCE_DEVICE = 'device';

    public const SOURCE_DEFAULT = 'default';

    public const SOURCE_NONE = 'none';

    public function __construct(
        public readonly ?float $latitude = null,
        public readonly ?float $longitude = null,
        public readonly ?string $city = null,
        public readonly string $source = self::SOURCE_NONE,
    ) {}

    public function hasCoordinates(): bool
    {
        return $this->latitude !== null && $this->longitude !== null;
    }

    /**
     * True only when the location belongs to the requester (explicit request
     * parameters, saved profile, or a recent device ping). The configured
     * fallback must never silently filter a user's results.
     */
    public function isUserDerived(): bool
    {
        return in_array($this->source, [
            self::SOURCE_REQUEST,
            self::SOURCE_PROFILE,
            self::SOURCE_DEVICE,
        ], true);
    }
}
