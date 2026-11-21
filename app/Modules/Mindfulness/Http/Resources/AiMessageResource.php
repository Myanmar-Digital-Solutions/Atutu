<?php

namespace App\Modules\Mindfulness\Http\Resources;

use App\Modules\Mindfulness\Models\AiMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AiMessage
 */
class AiMessageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'conversation_id' => $this->conversation_id,
            'role' => $this->role,
            'content' => $this->content,
            'language' => $this->language,
            'citations' => $this->citations,
            'is_saved' => (bool) $this->is_saved,
            'feedback' => $this->feedback,
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
