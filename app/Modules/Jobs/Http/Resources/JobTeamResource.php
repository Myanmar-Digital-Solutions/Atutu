<?php

namespace App\Modules\Jobs\Http\Resources;

use App\Modules\Jobs\Models\JobTeam;
use App\Modules\Jobs\Models\JobTeamMember;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin JobTeam
 */
class JobTeamResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $memberships = $this->relationLoaded('activeMembers') ? $this->activeMembers : null;
        $membership = $viewer === null ? null : ($memberships?->firstWhere('user_id', $viewer->id));
        $isMember = isset($this->is_member)
            ? (bool) $this->is_member
            : ($membership !== null
                || ($viewer !== null && ! $this->relationLoaded('activeMembers') && $this->hasActiveMember($viewer)));

        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'slug' => $this->slug,
            'name' => $this->name,
            'profession' => $this->profession,
            'headline' => $this->headline,
            'description' => $this->description,
            'about' => $this->about,
            'skills' => $this->skills ?? [],
            'languages' => $this->languages ?? [],
            'service_area' => $this->service_area,
            'city' => $this->city,
            'country_code' => $this->country_code,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'availability' => $this->availability ?? [],
            'min_rate' => $this->min_rate,
            'max_rate' => $this->max_rate,
            'currency' => $this->currency,
            'avatar_url' => $this->avatar_url,
            'cover_url' => $this->cover_url,
            'visibility' => $this->visibility,
            'is_active' => (bool) $this->is_active,
            'is_verified' => (bool) $this->is_verified,
            'verified_at' => optional($this->verified_at)->toIso8601String(),
            'is_suspended' => $this->isSuspended(),
            'suspension_reason' => $this->when($isMember, fn () => $this->suspension_reason),
            'rating_avg' => round((float) $this->rating_avg, 2),
            'reviews_count' => (int) $this->reviews_count,
            'completed_engagements' => (int) $this->completed_engagements,
            'total_earnings' => $this->when($isMember, fn () => (int) $this->total_earnings),
            'invite_code' => $this->when($isMember, fn () => $this->invite_code),
            'share_url' => $this->slug === null ? null : rtrim((string) config('app.url'), '/').'/crew/'.$this->slug,
            'is_member' => $isMember,
            'is_owner' => $viewer !== null && $this->owner_id === $viewer->id,
            'can_manage' => $viewer !== null && $this->owner_id === $viewer->id,
            'members_count' => $this->when(
                isset($this->members_count),
                fn () => (int) $this->members_count,
            ),
            'owner' => $this->whenLoaded('owner', fn () => $this->owner === null ? null : [
                'id' => $this->owner->id,
                'name' => $this->owner->displayName(),
                'username' => $this->owner->username,
                'avatar_url' => $this->owner->avatar_url,
            ]),
            'members' => $this->when($memberships !== null, fn () => $memberships
                ->map(fn (JobTeamMember $member) => [
                    'user_id' => $member->user_id,
                    'role' => $member->role,
                    'title' => $member->title,
                    'name' => $member->user?->displayName(),
                    'username' => $member->user?->username,
                    'avatar_url' => $member->user?->avatar_url,
                    'skills' => $member->skills ?? [],
                    'availability' => $member->availability ?? [],
                    'hourly_rate' => $member->hourly_rate,
                    'is_public' => (bool) $member->is_public,
                    'completed_count' => (int) $member->completed_count,
                    'payout_bps' => $isMember ? (int) $member->payout_bps : null,
                    'joined_at' => optional($member->joined_at)->toIso8601String(),
                ])
                ->values()
                ->all()),
            'payout_plan' => $this->when($isMember && $this->relationLoaded('activeMembers'), fn () => $memberships
                ->map(fn (JobTeamMember $member) => [
                    'user_id' => $member->user_id,
                    'role' => $member->role === JobTeam::ROLE_OWNER ? 'lead' : 'member',
                    'bps' => $member->role === JobTeam::ROLE_OWNER
                        ? max(0, 10000 - (int) $memberships
                            ->where('role', '!=', JobTeam::ROLE_OWNER)
                            ->sum('payout_bps'))
                        : (int) $member->payout_bps,
                    'name' => $member->user?->displayName(),
                ])
                ->values()
                ->all()),
            'shares' => $this->whenLoaded('shares', fn () => JobShareResource::collection(
                $this->shares,
            )->resolve($request)),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
