<?php

namespace App\Modules\DocScan\Http\Resources;

use App\Modules\DocScan\Models\DocScanSignature;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A signature the member has drawn or photographed.
 *
 * The PNG itself is served through the API rather than as a stored path: a saved signature is
 * the most reusable piece of identity a scanner holds, and a leaked URL to it is a blank cheque.
 */
class DocScanSignatureResource extends JsonResource
{
    public function __construct(private readonly DocScanSignature $model)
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
            'created_from' => (string) $this->model->created_from,
            'ink_color' => (string) $this->model->ink_color,
            'width' => (int) $this->model->width,
            'height' => (int) $this->model->height,
            'bytes' => (int) $this->model->bytes,
            'is_default' => (bool) $this->model->is_default,
            'image_path' => 'docscan/signatures/'.$this->model->id.'/image',
            'created_at' => $this->model->created_at?->toIso8601String(),
        ];
    }
}
