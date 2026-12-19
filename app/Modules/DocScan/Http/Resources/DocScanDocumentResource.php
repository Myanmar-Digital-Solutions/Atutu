<?php

namespace App\Modules\DocScan\Http\Resources;

use App\Modules\DocScan\Models\DocScanDocument;
use App\Modules\DocScan\Models\DocScanPage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A scan as the library and the detail sheet both draw it.
 *
 * `page_count`, `size_bytes` and `ocr_status` are the columns the service keeps in step, not
 * a count taken here, so a list of two hundred documents costs two hundred row reads rather
 * than two hundred joins.
 *
 * `abilities` and `locked` are the client's instructions: a phone that has to guess whether
 * it may share draws a button that the server then refuses.
 */
class DocScanDocumentResource extends JsonResource
{
    public function __construct(
        private readonly DocScanDocument $model,
        private readonly bool $locked = false,
        private readonly bool $withPages = true,
    ) {
        parent::__construct($model);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $mine = $viewer !== null && (int) $this->model->user_id === (int) $viewer->id;

        return [
            'id' => (int) $this->model->id,
            'number' => (string) $this->model->number,
            'title' => (string) $this->model->title,
            'doc_type' => (string) $this->model->doc_type,
            'status' => (string) $this->model->status,
            'source' => (string) $this->model->source,
            'folder_id' => $this->model->folder_id === null ? null : (int) $this->model->folder_id,
            'folder_name' => $this->model->folder?->name,
            'tags' => (array) $this->model->tags,
            'is_favorite' => (bool) $this->model->is_favorite,
            'is_locked' => (bool) $this->model->is_locked,
            'has_passcode' => $this->model->hasPasscode(),
            'locked' => $this->locked,
            'is_credential' => $this->model->isCredential(),
            'page_count' => (int) $this->model->page_count,
            'size_bytes' => (int) $this->model->size_bytes,
            'ocr_status' => (string) $this->model->ocr_status,
            'ocr_lang' => (string) $this->model->ocr_lang,
            'ocr_chars' => (int) $this->model->ocr_chars,
            'ocr_at' => $this->model->ocr_at?->toIso8601String(),
            'expires_at' => $this->model->expires_at?->toIso8601String(),
            'cover_path' => $this->locked ? null : 'docscan/documents/'.$this->model->id.'/cover',
            'abilities' => $this->model->abilitiesFor($viewer),
            'review_role' => $this->model->reviewRoleFor($viewer),
            // A reviewer sees whose paper they are reading; a member browsing their own library
            // does not need the id of themselves repeated on every row.
            'owner' => $mine ? null : ($this->model->owner === null ? null : [
                'id' => (int) $this->model->user_id,
                'name' => (string) $this->model->owner->name,
            ]),
            'pages' => $this->withPages && $this->model->relationLoaded('pages')
                ? $this->model->pages->sortBy('position')
                    ->map(fn (DocScanPage $page): array => (new DocScanPageResource($page, $this->locked))->toArray($request))
                    ->values()
                    ->all()
                : null,
            'created_at' => $this->model->created_at?->toIso8601String(),
            'updated_at' => $this->model->updated_at?->toIso8601String(),
        ];
    }
}
