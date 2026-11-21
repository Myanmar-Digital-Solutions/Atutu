<?php

namespace App\Modules\Shorts\Http\Resources;

use App\Modules\Users\Http\Resources\UserResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Modules\Shorts\Models\ShortComment
 */
class ShortCommentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'short_id' => $this->short_id,
            'body' => $this->body,
            'user' => $this->whenLoaded('user', fn () => $this->user === null
                ? null
                : (new UserResource($this->user))->resolve($request)),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
