<?php

namespace App\Modules\Users\Http\Resources;

use App\Modules\Mingalarpar\Services\MingalarparService;
use App\Modules\Shared\Support\AvatarStorage;
use App\Modules\Users\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    private bool $asSelf = false;

    public function asSelf(): static
    {
        $this->asSelf = true;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $isSelf = $this->asSelf || ($viewer !== null && $viewer->id === $this->id);
        $lastSeen = $this->visibleLastSeen($viewer, $isSelf);

        $data = [
            'id' => $this->id,
            'name' => $this->name,
            'username' => $this->username,
            'avatar_url' => app(AvatarStorage::class)->visibleFor($this->resource, $viewer, $isSelf),
            'about' => $this->about,
            'date_of_birth' => optional($this->date_of_birth)->toDateString(),
            'gender' => $this->gender,
            'account_type' => $this->account_type ?? User::ACCOUNT_TYPE_NORMAL,
            'account_type_label' => $this->accountTypeLabel(),
            'location' => $this->location,
            'location_city' => $this->location_city,
            'website' => $this->website,
            'is_verified' => $this->isVerified(),
            'last_seen_at' => optional($lastSeen)->toIso8601String(),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];

        if ($isSelf) {
            $data += [
                'phone' => $this->phone,
                'email' => $this->email,
                'discoverable' => (bool) $this->discoverable,
                'message_privacy' => $this->message_privacy,
                'call_privacy' => $this->call_privacy,
                'ringtone_style' => $this->ringtone_style ?: User::RINGTONE_CLASSIC,
                'caller_identity' => $this->caller_identity ?: User::CALLER_IDENTITY_FULL,
                'has_pin' => $this->pin_hash !== null,
                'last_seen_visibility' => $this->last_seen_visibility,
                'profile_photo_visibility' => $this->profile_photo_visibility,
                'location_privacy' => $this->location_privacy,
                'moments_visible_days' => (int) $this->moments_visible_days,
                'read_receipts' => (bool) $this->read_receipts,
                'push_notifications' => (bool) $this->push_notifications,
                'push_previews' => (bool) $this->push_previews,
                'location_lat' => $this->location_lat === null ? null : (float) $this->location_lat,
                'location_lng' => $this->location_lng === null ? null : (float) $this->location_lng,
                'location_updated_at' => optional($this->location_updated_at)->toIso8601String(),
                'verified_at' => optional($this->verified_at)->toIso8601String(),
                'deactivated_at' => optional($this->deactivated_at)->toIso8601String(),
                'is_admin' => (bool) $this->is_admin,
                'is_mingalarpar_partner' => (bool) app(MingalarparService::class)
                    ->partnerForUser($this->resource)?->isUsable(),
            ];
        }

        return $data;
    }

    private function visibleLastSeen(?User $viewer, bool $isSelf): mixed
    {
        if ($isSelf) {
            return $this->last_seen_at;
        }

        if ($viewer === null) {
            return $this->last_seen_visibility === User::PRIVACY_EVERYONE
                ? $this->last_seen_at
                : null;
        }

        return match ($this->last_seen_visibility) {
            User::PRIVACY_CONTACTS => $this->hasInContacts($viewer->id)
                ? $this->last_seen_at
                : null,
            User::PRIVACY_NOBODY => null,
            default => $this->last_seen_at,
        };
    }
}
