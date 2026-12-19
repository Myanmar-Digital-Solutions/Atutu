<?php

namespace App\Modules\DocScan\Http\Resources;

use App\Modules\DocScan\Models\DocScanComment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a colleague said about a scan, and where on the page they said it.
 *
 * `anchor` is a point in that page's 0..1 space, so the note still sits on the same clause
 * after the member re-crops; the client draws it as a pin rather than a pixel offset.
 */
class DocScanCommentResource extends JsonResource
{
    public function __construct(private readonly DocScanComment $model)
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
            'document_id' => (int) $this->model->document_id,
            'page_id' => $this->model->page_id === null ? null : (int) $this->model->page_id,
            'body' => (string) $this->model->body,
            'anchor' => $this->model->isPinned() ? $this->model->anchor : null,
            'author' => [
                'id' => (int) $this->model->author_id,
                'name' => (string) ($this->model->author?->name ?? 'A member'),
            ],
            'created_at' => $this->model->created_at?->toIso8601String(),
        ];
    }
}
