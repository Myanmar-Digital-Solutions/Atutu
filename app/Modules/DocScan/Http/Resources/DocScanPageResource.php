<?php

namespace App\Modules\DocScan\Http\Resources;

use App\Modules\DocScan\Models\DocScanPage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One page of a scan, as the viewer and the editor both need it.
 *
 * No filesystem path crosses the wire. The client gets `image_path`, a route under its own
 * API base, because the picture is only ever served after the document's visibility rules
 * and the passcode have been checked — a stored path would be a link around both.
 *
 * `locked` is stated per page rather than only on the document, so a viewer showing twelve
 * thumbnails can grey the ones it cannot fetch without holding a second model of the rules.
 */
class DocScanPageResource extends JsonResource
{
    public function __construct(private readonly DocScanPage $model, private readonly bool $locked = false)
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
            'position' => (int) $this->model->position,
            'width' => (int) $this->model->width,
            'height' => (int) $this->model->height,
            'original_width' => (int) $this->model->original_width,
            'original_height' => (int) $this->model->original_height,
            'rotation' => (int) $this->model->rotation,
            'filter' => (string) $this->model->filter,
            'quad' => $this->locked ? null : $this->model->quad(),
            'enhance' => (array) $this->model->enhance,
            'watermark' => (array) $this->model->watermark,
            'annotations' => (array) $this->model->annotations,
            'signature_id' => $this->model->signature_id === null ? null : (int) $this->model->signature_id,
            'bytes' => (int) $this->model->displayBytes(),
            'has_original' => filled($this->model->original_path),
            'is_cropped' => $this->model->isCropped(),
            'needs_processing' => $this->model->needsProcessing(),
            'ocr_chars' => strlen((string) $this->model->ocr_text),
            'ocr_confidence' => $this->model->ocr_confidence === null ? null : (int) $this->model->ocr_confidence,
            'ocr_at' => $this->model->ocr_at?->toIso8601String(),
            'locked' => $this->locked,
            'image_path' => $this->locked
                ? null
                : 'docscan/documents/'.$this->model->document_id.'/pages/'.$this->model->id.'/image',
            'created_at' => $this->model->created_at?->toIso8601String(),
            'updated_at' => $this->model->updated_at?->toIso8601String(),
        ];
    }
}
