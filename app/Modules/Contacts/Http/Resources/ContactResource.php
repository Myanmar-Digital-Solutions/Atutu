<?php

namespace App\Modules\Contacts\Http\Resources;

use App\Modules\Users\Http\Resources\UserResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ContactResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'phone' => $this->phone,
            'matched_user' => $this->matchedUser ? new UserResource($this->matchedUser) : null,
            'last_synced_at' => optional($this->last_synced_at)->toIso8601String(),
        ];
    }
}
