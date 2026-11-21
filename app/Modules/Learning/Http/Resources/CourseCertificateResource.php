<?php

namespace App\Modules\Learning\Http\Resources;

use App\Modules\Learning\Models\CourseCertificate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CourseCertificate
 */
class CourseCertificateResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'certificate_number' => $this->certificate_number,
            'verification_code' => $this->verification_code,
            'recipient_name' => $this->recipient_name,
            'course_title' => $this->course_title,
            'category' => $this->category,
            'issuer_name' => $this->issuer_name,
            'issuer_type' => $this->issuer_type,
            'status' => $this->status(),
            'is_valid' => $this->isValid(),
            'issued_at' => optional($this->issued_at)->toIso8601String(),
            'expires_at' => optional($this->expires_at)->toIso8601String(),
            'revoked_at' => optional($this->revoked_at)->toIso8601String(),
            'revocation_reason' => $this->revocation_reason,
            'is_relevant' => $this->when(
                array_key_exists('is_relevant', $this->resource->getAttributes()),
                fn () => (bool) $this->resource->is_relevant,
            ),
            'course' => $this->whenLoaded('course', fn () => $this->course === null ? null : [
                'id' => $this->course->id,
                'title' => $this->course->title,
                'slug' => $this->course->slug,
                'category' => $this->course->category,
                'level' => $this->course->level,
                'thumbnail_url' => $this->course->thumbnail_url,
            ]),
            'business' => $this->whenLoaded('business', fn () => $this->business === null ? null : [
                'id' => $this->business->id,
                'name' => $this->business->name,
                'slug' => $this->business->slug,
                'logo_url' => $this->business->logo_url,
            ]),
            'issuer' => $this->whenLoaded('issuer', fn () => $this->issuer === null ? null : [
                'id' => $this->issuer->id,
                'name' => $this->issuer->displayName(),
                'username' => $this->issuer->username,
                'avatar_url' => $this->issuer->avatar_url,
            ]),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
