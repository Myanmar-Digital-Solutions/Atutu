<?php

namespace App\Modules\Mindfulness\Http\Resources;

use App\Modules\Mindfulness\Models\MonkQuestion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin MonkQuestion
 */
class MonkQuestionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $own = (int) $request->user()?->id === (int) $this->user_id;

        return [
            'id' => $this->id,
            'question' => $this->question,
            'category' => $this->category,
            'status' => $this->status,
            'answer' => $this->when($own || ($this->is_public && $this->status === MonkQuestion::STATUS_ANSWERED), $this->answer),
            'answered_at' => $this->when(
                $own || ($this->is_public && $this->status === MonkQuestion::STATUS_ANSWERED),
                fn () => optional($this->answered_at)->toIso8601String(),
            ),
            'answered_by' => $this->when($own || $this->is_public, fn () => $this->answerer?->name),
            'is_public' => $this->when($own, fn () => (bool) $this->is_public),
            'is_mine' => $own,
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
