<?php

namespace App\Modules\Markets\Http\Controllers;

use App\Modules\Markets\Services\MarketDirectory;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shared\Models\City;
use App\Modules\Shared\Models\Country;
use App\Modules\Shared\Support\MarketContext;
use Illuminate\Http\JsonResponse;

class MarketController extends Controller
{
    /**
     * Public market directory: countries, their currency/locale rules and cities.
     */
    public function index(MarketDirectory $directory): JsonResponse
    {
        return response()->json([
            'default_country' => strtoupper((string) config('markets.default_country', 'MM')),
            'default_currency' => strtoupper((string) config('markets.base_currency', 'ATT')),
            'countries' => $directory->countriesWithCities()
                ->map(fn (Country $country): array => [
                    'code' => $country->code,
                    'name' => $country->name,
                    'native_name' => $country->native_name,
                    'dial_code' => $country->dial_code,
                    'currency' => $country->currency_code,
                    'timezone' => $country->timezone,
                    'default_locale' => $country->default_locale,
                    'locales' => $country->locales ?? [],
                    'cities' => $country->cities
                        ->map(fn (City $city): array => [
                            'slug' => $city->slug,
                            'name' => $city->name,
                            'native_name' => $city->native_name,
                            'latitude' => $city->latitude,
                            'longitude' => $city->longitude,
                            'timezone' => $city->timezone,
                        ])
                        ->values()
                        ->all(),
                ])
                ->values()
                ->all(),
        ]);
    }

    /**
     * The market this request resolved to, after headers/profile/defaults.
     */
    public function current(MarketContext $market): JsonResponse
    {
        return response()->json($market->toArray());
    }
}
