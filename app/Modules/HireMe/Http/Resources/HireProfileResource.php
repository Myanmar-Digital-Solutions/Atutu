<?php

namespace App\Modules\HireMe\Http\Resources;

use App\Modules\HireMe\Models\HireProfile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin HireProfile
 */
class HireProfileResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $isMine = $viewer !== null && $this->user_id === $viewer->id;

        return [
            'id' => $this->id,
            'provider_type' => $this->provider_type,
            'profession' => $this->profession,
            'profession_label' => $this->professionDefinition?->name_en,
            'profession_label_mm' => $this->professionDefinition?->name_mm,
            'profession_icon' => $this->professionDefinition?->icon,
            'profession_group' => $this->professionDefinition?->group,
            'profession_requires_license' => (bool) ($this->professionDefinition?->requires_license ?? false),
            'headline' => $this->headline,
            'bio' => $this->bio,
            'business_name' => $this->business_name,
            'credentials' => $this->credentials,
            'license_number' => $isMine ? $this->license_number : null,
            'has_license' => $this->license_number !== null && $this->license_number !== '',
            'hourly_rate' => (int) $this->hourly_rate,
            'currency' => $this->currency,
            'experience_years' => (int) $this->experience_years,
            'service_radius_km' => (int) $this->service_radius_km,
            'base_address' => $this->base_address,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'is_online' => (bool) $this->is_online,
            'available_now' => (bool) $this->available_now,
            'status' => $this->status,
            'rejection_reason' => $isMine ? $this->rejection_reason : null,
            'rating_avg' => (float) $this->rating_avg,
            'ratings_count' => (int) $this->ratings_count,
            'jobs_completed' => (int) $this->jobs_completed,
            'cancelled_jobs' => $isMine ? (int) $this->cancelled_jobs : null,
            'total_earnings' => $isMine ? (int) $this->total_earnings : null,
            'is_mine' => $isMine,
            'distance_km' => $this->getAttribute('distance_km'),
            'last_online_at' => optional($this->last_online_at)->toIso8601String(),
            'user' => $this->whenLoaded('user', fn () => $this->user === null ? null : [
                'id' => $this->user->id,
                'name' => $this->user->displayName(),
                'username' => $this->user->username,
                'avatar_url' => $this->user->avatar_url,
                'phone' => $isMine ? $this->user->phone : null,
            ]),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
