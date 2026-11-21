<?php

namespace App\Modules\Notifications\Http\Resources;

use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Notifications\Support\NotificationCategory;
use App\Modules\Notifications\Support\NotificationTarget;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin UserNotification
 */
class NotificationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'group' => NotificationCategory::for((string) $this->type),
            'title' => $this->title,
            'body' => $this->body,
            'data' => $this->data,
            'target' => NotificationTarget::for($this->resource),
            'is_read' => $this->isRead(),
            'read_at' => optional($this->read_at)->toIso8601String(),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
