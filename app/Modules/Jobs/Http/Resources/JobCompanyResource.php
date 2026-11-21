<?php

namespace App\Modules\Jobs\Http\Resources;

use App\Modules\Jobs\Models\JobCompany;
use App\Modules\Jobs\Support\JobCompanyMediaStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin JobCompany
 */
class JobCompanyResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $media = app(JobCompanyMediaStorage::class);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'tagline' => $this->tagline,
            'description' => $this->description,
            'logo_url' => $media->url($this->logo_path),
            'cover_url' => $this->when($this->cover_path !== null, fn () => $media->url($this->cover_path)),
            'website_url' => $this->website_url,
            'industry' => $this->industry,
            'company_size' => $this->company_size,
            'company_size_label' => $this->company_size === JobCompany::SIZE_UNKNOWN
                ? 'Not specified'
                : $this->company_size.' employees',
            'headquarters' => $this->headquarters,
            'founded_year' => $this->founded_year,
            'specialties' => array_values($this->specialties ?? []),
            'verified' => $this->isVerified(),
            'is_active' => (bool) $this->is_active,
            'followers_count' => (int) ($this->followers_count ?? $this->whenLoaded('follows', fn () => $this->follows->count(), 0)),
            'open_postings_count' => (int) ($this->open_postings_count ?? 0),
            'is_following' => (bool) ($this->is_following ?? false),
            'can_manage' => $viewer !== null && $this->manages($viewer),
            'business' => $this->whenLoaded('business', fn () => $this->business === null ? null : [
                'id' => $this->business->id,
                'name' => $this->business->name,
                'slug' => $this->business->slug,
            ]),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
