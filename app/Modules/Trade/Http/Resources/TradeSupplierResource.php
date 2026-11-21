<?php

namespace App\Modules\Trade\Http\Resources;

use App\Modules\Trade\Models\TradeOrganization;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Public supplier card. Private KYB identifiers never appear here.
 *
 * @mixin TradeOrganization
 */
class TradeSupplierResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $completeness = $this->supplierProfileCompleteness();
        $reminderDays = max(1, (int) config('atutu.trades.verification.reminder_days', 30));

        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'name' => $this->name,
            'slug' => $this->slug,
            'country_code' => $this->country_code,
            'city' => $this->city,
            'region' => $this->region,
            'description' => $this->description,
            'logo_url' => $this->logo_url,
            'website' => $this->website,
            'established_year' => $this->established_year,
            'employee_count_band' => $this->employee_count_band,
            'verification_status' => $this->verification_status,
            'is_verified' => $this->isVerified(),
            'verified_at' => optional($this->verified_at)->toIso8601String(),
            'verification_expires_at' => optional($this->verification_expires_at)->toIso8601String(),
            'renewal_due' => $this->isVerified()
                && $this->verification_expires_at !== null
                && $this->verification_expires_at->lessThanOrEqualTo(now()->addDays($reminderDays)),
            'profile_completeness' => $completeness['score'],
            'profile_missing' => $completeness['missing'],
            'tier' => $this->tier,
            'rating_avg' => (float) $this->rating_avg,
            'rating_count' => (int) $this->rating_count,
            'orders_count' => (int) $this->orders_count,
            'response_rate_bps' => $this->response_rate_bps,
            'business_type' => $this->whenLoaded('supplierProfile', fn () => $this->supplierProfile?->business_type),
            'certifications' => $this->whenLoaded('supplierProfile', fn () => $this->supplierProfile?->certifications ?? []),
            'incoterms' => $this->whenLoaded('supplierProfile', fn () => $this->supplierProfile?->incoterms ?? []),
            'supplier_profile' => $this->whenLoaded('supplierProfile', fn () => $this->supplierProfile === null ? null : [
                'business_type' => $this->supplierProfile->business_type,
                'year_established' => $this->supplierProfile->year_established,
                'factory_area_sqm' => $this->supplierProfile->factory_area_sqm,
                'employee_count' => $this->supplierProfile->employee_count,
                'production_lines' => $this->supplierProfile->production_lines,
                'main_markets' => $this->supplierProfile->main_markets,
                'certifications' => $this->supplierProfile->certifications,
                'port_of_loading' => $this->supplierProfile->port_of_loading,
                'incoterms' => $this->supplierProfile->incoterms,
                'payment_terms' => $this->supplierProfile->payment_terms,
                'lead_time_days' => $this->supplierProfile->lead_time_days,
                'sample_available' => $this->supplierProfile->sample_available,
                'oem_odm' => $this->supplierProfile->oem_odm,
                'capabilities' => $this->supplierProfile->capabilities,
            ]),
            'products_count' => $this->whenCounted('products'),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
