<?php

namespace App\Modules\Trade\Http\Resources;

use App\Modules\Trade\Models\TradeOrganization;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TradeOrganization
 */
class TradeOrganizationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $member = $viewer === null ? null : $this->memberFor($viewer);

        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'name' => $this->name,
            'legal_name' => $this->legal_name,
            'slug' => $this->slug,
            'country_code' => $this->country_code,
            'registration_no' => $member === null ? null : $this->registration_no,
            'tax_id' => $member === null ? null : $this->tax_id,
            'trade_license_no' => $member === null ? null : $this->trade_license_no,
            'gov_agency_code' => $this->gov_agency_code,
            'gov_level' => $this->gov_level,
            'established_year' => $this->established_year,
            'website' => $this->website,
            'logo_url' => $this->logo_url,
            'description' => $this->description,
            'address' => $member === null ? null : $this->address,
            'city' => $this->city,
            'region' => $this->region,
            'postal_code' => $member === null ? null : $this->postal_code,
            'contact_name' => $member === null ? null : $this->contact_name,
            'contact_phone' => $member === null ? null : $this->contact_phone,
            'contact_email' => $member === null ? null : $this->contact_email,
            'employee_count_band' => $this->employee_count_band,
            'annual_revenue_band' => $this->annual_revenue_band,
            'verification_status' => $this->verification_status,
            'is_verified' => $this->isVerified(),
            'verified_at' => optional($this->verified_at)->toIso8601String(),
            'verification_expires_at' => optional($this->verification_expires_at)->toIso8601String(),
            'tier' => $this->tier,
            'status' => $this->status,
            'can_trade' => $this->canTrade(),
            'rating_avg' => (float) $this->rating_avg,
            'rating_count' => (int) $this->rating_count,
            'orders_count' => (int) $this->orders_count,
            'response_rate_bps' => $this->response_rate_bps,
            'viewer_role' => $member?->role,
            'viewer_capabilities' => [
                'manage' => $member !== null && $member->canManage(),
                'sell' => $member !== null && in_array($member->role, ['owner', 'admin', 'sales'], true),
                'buy' => $member !== null && in_array($member->role, ['owner', 'admin', 'procurement'], true),
                'approve' => $member !== null && in_array($member->role, ['owner', 'approver'], true),
            ],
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
            'members' => $this->whenLoaded('members', fn () => $this->members->map(fn ($member) => [
                'id' => $member->id,
                'user_id' => $member->user_id,
                'role' => $member->role,
                'title' => $member->title,
                'status' => $member->status,
                'capabilities' => $member->capabilities,
                'joined_at' => optional($member->joined_at)->toIso8601String(),
                'user' => $member->relationLoaded('user') && $member->user !== null ? [
                    'id' => $member->user->id,
                    'name' => $member->user->displayName(),
                    'username' => $member->user->username,
                    'avatar_url' => $member->user->avatar_url,
                ] : null,
            ])->values()->all()),
            'verifications_count' => $this->whenCounted('verifications'),
            'products_count' => $this->whenCounted('products'),
            'created_at' => optional($this->created_at)->toIso8601String(),
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
