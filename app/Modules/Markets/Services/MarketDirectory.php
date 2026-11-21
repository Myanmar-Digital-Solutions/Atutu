<?php

namespace App\Modules\Markets\Services;

use App\Modules\Shared\Models\City;
use App\Modules\Shared\Models\Country;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

final class MarketDirectory
{
    public function country(string $code): ?Country
    {
        return Country::query()
            ->active()
            ->whereRaw('UPPER(code) = ?', [strtoupper($code)])
            ->first();
    }

    public function findCity(int $id): ?City
    {
        return City::query()->active()->whereKey($id)->first();
    }

    /**
     * Match a slug, display name or "Pyin Oo Lwin"-style text inside one country.
     */
    public function city(string $countryCode, string $slugOrName): ?City
    {
        $name = strtolower(trim($slugOrName));

        if ($name === '') {
            return null;
        }

        $slug = Str::slug($slugOrName);

        return City::query()
            ->active()
            ->where('country_code', strtoupper($countryCode))
            ->where(function ($query) use ($slug, $name): void {
                if ($slug !== '') {
                    $query->where('slug', $slug);
                }

                $query->orWhereRaw('LOWER(name) = ?', [$name]);
            })
            ->orderBy('position')
            ->first();
    }

    /**
     * Infer a market from a stored phone number (+959…, +66…, +65…, +60…).
     */
    public function countryCodeForPhone(string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if ($digits === '') {
            return null;
        }

        $countries = Country::query()->active()->get(['code', 'dial_code']);

        return $countries
            ->sortByDesc(fn (Country $country): int => strlen((string) $country->dial_code))
            ->first(fn (Country $country): bool => str_starts_with($digits, (string) $country->dial_code))
            ?->code;
    }

    /**
     * @return Collection<int, Country>
     */
    public function countriesWithCities(): Collection
    {
        return Country::query()
            ->active()
            ->ordered()
            ->with(['cities' => fn ($query) => $query->active()->ordered()])
            ->get();
    }
}
