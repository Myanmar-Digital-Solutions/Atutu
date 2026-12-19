<?php

namespace App\Modules\DocScan\Http\Resources;

use App\Modules\DocScan\Models\DocScanFolder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A shelf in the member's own filing cabinet.
 *
 * `document_count` is counted here rather than stored because a folder's contents change from
 * four different endpoints, and a stale total on a filing cabinet is exactly the kind of lie
 * that makes someone delete a folder they still need.
 */
class DocScanFolderResource extends JsonResource
{
    public function __construct(private readonly DocScanFolder $model, private readonly ?int $count = null)
    {
        parent::__construct($model);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->model->id,
            'name' => (string) $this->model->name,
            'color' => $this->model->color,
            'parent_id' => $this->model->parent_id === null ? null : (int) $this->model->parent_id,
            'sort_order' => (int) $this->model->sort_order,
            'is_active' => (bool) $this->model->is_active,
            'document_count' => $this->count ?? $this->model->documents()->count(),
            'created_at' => $this->model->created_at?->toIso8601String(),
            'updated_at' => $this->model->updated_at?->toIso8601String(),
        ];
    }
}
