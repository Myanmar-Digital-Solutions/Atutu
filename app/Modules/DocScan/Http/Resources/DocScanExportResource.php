<?php

namespace App\Modules\DocScan\Http\Resources;

use App\Modules\DocScan\Models\DocScanExport;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A finished export, or the honest record of one that failed.
 *
 * `error` is kept in the payload rather than swallowed: when a PDF of someone's land deed
 * cannot be assembled, the member is owed the reason, and the retry button needs to know
 * whether the row is still open.
 */
class DocScanExportResource extends JsonResource
{
    public function __construct(private readonly DocScanExport $model)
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
            'kind' => (string) $this->model->kind,
            'filename' => (string) $this->model->filename,
            'mime' => (string) $this->model->mime,
            'status' => (string) $this->model->status,
            'error' => $this->model->error,
            'bytes' => (int) $this->model->bytes,
            'is_readable' => $this->model->isReadable(),
            'expires_at' => $this->model->expires_at?->toIso8601String(),
            'download_path' => $this->model->isReadable() ? 'docscan/exports/'.$this->model->id.'/download' : null,
            'created_at' => $this->model->created_at?->toIso8601String(),
        ];
    }
}
