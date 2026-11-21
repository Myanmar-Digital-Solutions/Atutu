<?php

namespace App\Modules\Shared\Support;

/**
 * The country/city/currency a request is served in.
 *
 * Locale and timezone are carried for clients and later steps, but this class
 * never changes the framework locale or app timezone on its own.
 */
final class MarketContext
{
    public const SOURCE_HEADER = 'header';

    public const SOURCE_PROFILE = 'profile';

    public const SOURCE_DEFAULT = 'default';

    public function __construct(
        public readonly string $countryCode,
        public readonly ?string $countryName = null,
        public readonly ?string $citySlug = null,
        public readonly ?string $cityName = null,
        public readonly string $currencyCode = 'ATT',
        public readonly string $locale = 'en',
        public readonly string $timezone = 'UTC',
        public readonly string $source = self::SOURCE_DEFAULT,
    ) {}

    /**
     * @return array<string, string|null>
     */
    public function toArray(): array
    {
        return [
            'country_code' => $this->countryCode,
            'country_name' => $this->countryName,
            'city_slug' => $this->citySlug,
            'city_name' => $this->cityName,
            'currency' => $this->currencyCode,
            'locale' => $this->locale,
            'timezone' => $this->timezone,
            'source' => $this->source,
        ];
    }
}
