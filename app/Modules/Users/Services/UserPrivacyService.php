<?php

namespace App\Modules\Users\Services;

use App\Modules\Users\Models\User;
use App\Modules\Users\Models\UserBlock;

class UserPrivacyService
{
    public function blockedBetween(User $first, User $second): bool
    {
        if ($first->id === $second->id) {
            return false;
        }

        return UserBlock::query()
            ->where(function ($query) use ($first, $second) {
                $query->where('blocker_id', $first->id)->where('blocked_id', $second->id);
            })
            ->orWhere(function ($query) use ($first, $second) {
                $query->where('blocker_id', $second->id)->where('blocked_id', $first->id);
            })
            ->exists();
    }

    public function canStartConversation(User $from, User $to, bool $existing = false): bool
    {
        if ($this->blockedBetween($from, $to)) {
            return false;
        }

        if ($existing) {
            return true;
        }

        return $this->allows($to->message_privacy, $from, $to);
    }

    public function canCall(User $from, User $to): bool
    {
        if ($this->blockedBetween($from, $to)) {
            return false;
        }

        return $this->allows($to->call_privacy, $from, $to);
    }

    /**
     * Whether $viewer may see a live location shared by $owner.
     */
    public function canViewLocation(User $viewer, User $owner): bool
    {
        if ($viewer->id === $owner->id) {
            return true;
        }

        if ($this->blockedBetween($viewer, $owner)) {
            return false;
        }

        return $this->allows($owner->location_privacy, $viewer, $owner);
    }

    /**
     * @return list<int>
     */
    public function blockedUserIds(User $user): array
    {
        return UserBlock::query()
            ->where('blocker_id', $user->id)
            ->orWhere('blocked_id', $user->id)
            ->get()
            ->flatMap(fn (UserBlock $block) => [$block->blocker_id, $block->blocked_id])
            ->unique()
            ->reject(fn (int $id) => $id === $user->id)
            ->values()
            ->all();
    }

    private function allows(?string $privacy, User $from, User $to): bool
    {
        return match ($privacy) {
            User::PRIVACY_NOBODY => false,
            User::PRIVACY_CONTACTS => $to->hasInContacts($from->id),
            default => true,
        };
    }
}
