<?php

namespace App\Modules\Moments\Http\Resources;

use App\Modules\Moments\Models\MomentComment;
use App\Modules\Users\Http\Resources\UserResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin MomentComment
 */
class MomentCommentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'parent_id' => $this->parent_id,
            'body' => $this->body,
            'user' => $this->whenLoaded('user', fn () => $this->user === null
                ? null
                : (new UserResource($this->user))->resolve($request)),
            'reply_to' => $this->whenLoaded('replyTo', fn () => $this->replyTo === null
                ? null
                : (new UserResource($this->replyTo))->resolve($request)),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
