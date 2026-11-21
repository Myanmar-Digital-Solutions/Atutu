<?php

namespace App\Modules\Shared\Support;

use App\Modules\Markets\Services\MarketDirectory;
use App\Modules\Shared\Models\City;
use App\Modules\Shared\Models\Country;
use App\Modules\Users\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Resolve the market for a request:
 * explicit headers > profile country/city > phone dial code > platform default.
 *
 * When no country row exists (un-migrated database, unit tests that never seed
 * the directory), the resolver returns the configuration fallback, which keeps
 * the pre-multi-market behaviour.
 */
final class MarketResolver
{
    public function __construct(private readonly MarketDirectory $directory) {}

    public function resolve(?Request $request = null): MarketContext
    {
        $fallback = $this->fallback();

        if ($request === null) {
            return $fallback;
        }

        $countryHeader = strtoupper(trim((string) $request->header(
            (string) config('markets.header_country', 'X-Atutu-Country'),
        )));
        $cityHeader = trim((string) $request->header(
            (string) config('markets.header_city', 'X-Atutu-City'),
        ));

        $user = $countryHeader === '' ? $this->user($request) : null;

        $countryCode = $countryHeader !== ''
            ? $countryHeader
            : strtoupper(trim((string) ($user?->country_code ?? '')));

        $source = $countryHeader !== ''
            ? MarketContext::SOURCE_HEADER
            : MarketContext::SOURCE_DEFAULT;

        try {
            if ($countryCode === '' && $user !== null) {
                $countryCode = strtoupper((string) ($this->directory->countryCodeForPhone((string) $user->phone) ?? ''));
            }

            if ($countryCode !== '') {
                $source = $countryHeader !== ''
                    ? MarketContext::SOURCE_HEADER
                    : MarketContext::SOURCE_PROFILE;
            } else {
                $countryCode = $fallback->countryCode;
            }

            $country = preg_match('/^[A-Z]{2}$/', $countryCode) === 1
                ? $this->directory->country($countryCode)
                : null;
        } catch (QueryException) {
            // The market directory has not been migrated yet.
            return $fallback;
        }

        if ($country === null) {
            if ($countryHeader !== '') {
                throw ValidationException::withMessages([
                    'country' => ['The requested market is unknown or inactive.'],
                ]);
            }

            return $fallback;
        }

        $city = $this->city($country, $cityHeader, $user);

        return new MarketContext(
            countryCode: (string) $country->code,
            countryName: (string) $country->name,
            citySlug: $city?->slug,
            cityName: $city?->name,
            currencyCode: $this->currency($country, $fallback),
            locale: $this->locale($request, $country, $fallback),
            timezone: (string) ($city?->timezone ?: ($country->timezone ?: $fallback->timezone)),
            source: $source,
        );
    }

    private function city(Country $country, string $cityHeader, ?User $user): ?City
    {
        if ($cityHeader !== '') {
            $city = $this->directory->city((string) $country->code, $cityHeader);

            if ($city === null) {
                throw ValidationException::withMessages([
                    'city' => ['The requested city does not belong to the selected market.'],
                ]);
            }

            return $city;
        }

        if ($user !== null && $user->city_id !== null) {
            $city = $this->directory->findCity((int) $user->city_id);

            if ($city !== null && $city->country_code === $country->code) {
                return $city;
            }
        }

        $cityText = trim((string) ($user?->location_city ?? ''));

        if ($cityText !== '') {
            $city = $this->directory->city((string) $country->code, $cityText);

            if ($city !== null) {
                return $city;
            }
        }

        $defaultSlug = (string) config('markets.default_cities.'.$country->code, '');

        return $defaultSlug === '' ? null : $this->directory->city((string) $country->code, $defaultSlug);
    }

    private function currency(Country $country, MarketContext $fallback): string
    {
        $currency = strtoupper(trim((string) $country->currency_code));

        return preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : $fallback->currencyCode;
    }

    private function locale(Request $request, Country $country, MarketContext $fallback): string
    {
        $supported = array_values(array_filter(array_map(
            static fn (mixed $locale): string => strtolower(trim((string) $locale)),
            (array) ($country->locales ?? []),
        )));

        $accepted = strtolower((string) $request->header('Accept-Language', ''));
        $primary = trim(explode(';', explode(',', $accepted)[0] ?? '')[0] ?? '');
        $primary = explode('-', $primary)[0] ?? '';

        if ($primary !== '' && ($supported === [] || in_array($primary, $supported, true))) {
            return $primary;
        }

        $default = strtolower(trim((string) $country->default_locale));

        return $default !== '' ? $default : $fallback->locale;
    }

    private function user(Request $request): ?User
    {
        $user = $request->user('sanctum');

        return $user instanceof User ? $user : null;
    }

    private function fallback(): MarketContext
    {
        // Until a market resolves, a request still trades in the price currency.
        // The wallet rail stays ATT whatever the market, so it must not leak in
        // here and quote every shop, fare and job in ATT.
        $currency = strtoupper((string) config('atutu.money.price_currency', 'MMK'));

        return new MarketContext(
            countryCode: strtoupper((string) config('markets.default_country', 'MM')),
            currencyCode: preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : 'MMK',
            locale: strtolower((string) config('markets.default_locale', 'en')),
            timezone: (string) config('app.timezone', 'UTC'),
            source: MarketContext::SOURCE_DEFAULT,
        );
    }
}
