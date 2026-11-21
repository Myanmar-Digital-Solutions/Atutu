<?php

namespace App\Modules\Chat\Policies;

use App\Modules\Chat\Models\Conversation;
use App\Modules\Users\Models\User;

class ConversationPolicy
{
    public function view(User $user, Conversation $conversation): bool
    {
        return $conversation->participants()->whereKey($user->id)->exists();
    }

    public function send(User $user, Conversation $conversation): bool
    {
        return $this->view($user, $conversation);
    }
}
