<?php

namespace App\Modules\Awards\Http\Resources;

use App\Modules\Awards\Models\AwardNominee;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AwardNominee
 */
class AwardNomineeResource extends JsonResource
{
    /**
     * @param  bool  $revealed  Whether this category's result envelope is already open.
     * @param  bool  $liveCounts  Whether running totals are public before the reveal.
     */
    public function __construct(
        $resource,
        private readonly bool $revealed = false,
        private readonly bool $liveCounts = false,
    ) {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $showCounts = $this->revealed || $this->liveCounts;

        return [
            'id' => (int) $this->id,
            'category_id' => (int) $this->award_category_id,
            'name' => $this->name,
            'name_myanmar' => $this->name_myanmar,
            'work_title' => $this->work_title,
            'work_url' => $this->work_url,
            'representative_name' => $this->representative_name,
            'bio' => $this->bio,
            'cover_image_url' => $this->cover_image_url,
            'position' => (int) $this->position,
            'status' => $this->status,
            'is_winner' => $this->revealed && $this->status === AwardNominee::STATUS_WINNER,
            'vendor_id' => $this->vendor_id === null ? null : (int) $this->vendor_id,
            'user_id' => $this->user_id === null ? null : (int) $this->user_id,
            'votes' => $showCounts ? (int) $this->votes_count : null,
            'nominations' => (int) $this->nominations_count,
            'jury_score' => $this->revealed ? (float) $this->jury_score : null,
        ];
    }
}
