<?php

namespace App\Modules\HireMe\Services;

use App\Modules\Chat\Models\Conversation;
use App\Modules\Users\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;

class HireConversationService
{
    public function between(User $first, User $second): Conversation
    {
        $directKey = Conversation::directKeyFor($first->id, $second->id);
        $conversation = Conversation::query()->where('direct_key', $directKey)->first();

        if ($conversation === null) {
            try {
                $conversation = Conversation::query()->create([
                    'direct_key' => $directKey,
                    'type' => 'direct',
                    'created_by' => $first->id,
                ]);
            } catch (UniqueConstraintViolationException) {
                $conversation = Conversation::query()
                    ->where('direct_key', $directKey)
                    ->firstOrFail();
            }

            if ($conversation->wasRecentlyCreated) {
                $conversation->participants()->attach([$first->id, $second->id]);
            }
        }

        if (! $conversation->participants()->whereKey($first->id)->exists()) {
            $conversation->participants()->attach($first->id);
        }

        if (! $conversation->participants()->whereKey($second->id)->exists()) {
            $conversation->participants()->attach($second->id);
        }

        return $conversation;
    }
}
