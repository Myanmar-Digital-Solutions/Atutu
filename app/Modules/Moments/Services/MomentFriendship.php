<?php

namespace App\Modules\Moments\Services;

use App\Modules\Contacts\Models\Contact;
use App\Modules\Users\Models\User;

/**
 * WeChat Moments is a friends-only space. Because Atutu mirrors phone books,
 * a friendship exists only when both users have each other as matched contacts.
 */
class MomentFriendship
{
    /**
     * @var array<int, list<int>>
     */
    private array $friendIds = [];

    /**
     * @var array<string, bool>
     */
    private array $pairs = [];

    /**
     * @return list<int>
     */
    public function friendIds(User $user): array
    {
        if (array_key_exists($user->id, $this->friendIds)) {
            return $this->friendIds[$user->id];
        }

        $ids = Contact::query()
            ->where('user_id', $user->id)
            ->whereNotNull('matched_user_id')
            ->whereIn('matched_user_id', Contact::query()
                ->where('matched_user_id', $user->id)
                ->select('user_id'))
            ->pluck('matched_user_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        return $this->friendIds[$user->id] = $ids;
    }

    public function areFriends(User $first, User $second): bool
    {
        if ($first->id === $second->id) {
            return false;
        }

        $key = min($first->id, $second->id).':'.max($first->id, $second->id);

        if (array_key_exists($key, $this->pairs)) {
            return $this->pairs[$key];
        }

        $friends = Contact::query()
            ->where('user_id', $first->id)
            ->where('matched_user_id', $second->id)
            ->exists()
            && Contact::query()
                ->where('user_id', $second->id)
                ->where('matched_user_id', $first->id)
                ->exists();

        return $this->pairs[$key] = $friends;
    }
}
