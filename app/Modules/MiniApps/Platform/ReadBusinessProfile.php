<?php

namespace App\Modules\MiniApps\Platform;

use App\Modules\MiniApps\Models\Business;
use App\Modules\MiniApps\Platform\Contracts\CapabilityHandler;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;

/**
 * Hands a place's public profile to whichever mini app is standing on it.
 *
 * Restaurants, promotions and nearby all need the same answer for the same row, and
 * none of them should learn how the businesses table is shaped to get it.
 */
final class ReadBusinessProfile implements CapabilityHandler
{
    public function capability(): string
    {
        return 'businesses.profile';
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'business_id' => ['required_without:slug', 'nullable', 'integer', 'min:1'],
            'slug' => ['required_without:business_id', 'nullable', 'string', 'max:120'],
        ];
    }

    public function handle(CapabilityRequest $request): CapabilityResult
    {
        $query = Business::query()->where('is_active', true);

        $business = $request->has('business_id')
            ? (clone $query)->find((int) $request->required('business_id'))
            : $query->where('slug', $request->required('slug'))->first();

        if ($business === null) {
            return CapabilityResult::failed('No such business.', 404);
        }

        return CapabilityResult::ok([
            'business_id' => $business->id,
            'name' => $business->name,
            'slug' => $business->slug,
            'category' => $business->category,
            'subcategory' => $business->subcategory,
            'business_type' => $business->business_type,
            'description' => $business->description,
            'phone' => $business->phone,
            'address' => $business->address ?? null,
            'latitude' => $business->latitude,
            'longitude' => $business->longitude,
            'vendor_id' => $business->vendor_id,
            'link' => MiniAppLink::make('business', 'business', ['id'], label: (string) $business->name)->toArray(),
        ], 'Business profile read.');
    }
}
