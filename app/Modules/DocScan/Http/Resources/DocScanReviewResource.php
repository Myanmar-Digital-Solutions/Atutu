<?php

namespace App\Modules\DocScan\Http\Resources;

use App\Modules\DocScan\Models\DocScanReview;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One seat on one document, and whether the person in it has taken it yet.
 *
 * `state` is the row both sides act on: an owner sees who has not answered, and the invited
 * member sees the invitation in their own list until they accept or decline. The role travels as
 * text rather than a number so a client can label it without keeping a table of its own.
 */
class DocScanReviewResource extends JsonResource
{
    public function __construct(private readonly DocScanReview $model)
    {
        parent::__construct($model);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();

        return [
            'id' => (int) $this->model->id,
            'document_id' => (int) $this->model->document_id,
            'role' => (string) $this->model->role,
            'state' => (string) $this->model->state,
            'accepted' => $this->model->accepted(),
            'may_edit' => $this->model->mayEdit(),
            'may_comment' => $this->model->mayComment(),
            'reviewer' => [
                'id' => (int) $this->model->reviewer_id,
                'name' => (string) ($this->model->reviewer?->name ?? 'A member'),
                // The number only travels to the invitee's own copy of this row. An owner who
                // invited by phone already typed it, and a document that lists its colleagues'
                // numbers is a contact list the scan was never meant to become.
                'phone' => $viewer !== null && (int) $viewer->id === (int) $this->model->reviewer_id
                    ? (string) ($this->model->reviewer?->phone ?? '')
                    : null,
            ],
            'invited_by' => [
                'id' => (int) $this->model->invited_by,
                'name' => (string) ($this->model->inviter?->name ?? 'A member'),
            ],
            'created_at' => $this->model->created_at?->toIso8601String(),
            'responded_at' => $this->model->responded_at?->toIso8601String(),
        ];
    }
}
