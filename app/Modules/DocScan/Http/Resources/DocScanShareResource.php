<?php

namespace App\Modules\DocScan\Http\Resources;

use App\Modules\DocScan\Models\DocScanShare;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A share link as its owner reads it.
 *
 * `uses` and `last_seen_at` are the point of the row: a member who sent a quotation to a
 * customer wants to know it was opened, and a member who lost their phone wants to know
 * whether the link outlived it. The password itself is never in the payload — only the fact
 * that the door has one.
 */
class DocScanShareResource extends JsonResource
{
    public function __construct(private readonly DocScanShare $model)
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
            'token' => (string) $this->model->token,
            // `link_base` is the operator's public viewer page, which this deployment may not
            // have; without it the link is the API door itself, which is readable in a browser
            // and is what the mobile app opens. A made-up prettier URL would be a broken link
            // pasted into a messenger.
            'url' => $this->url(),
            'api_path' => 'docscan/links/'.$this->model->token,
            'mode' => (string) $this->model->mode,
            'note' => $this->model->note,
            'has_password' => $this->model->requiresPassword(),
            'allow_download' => (bool) $this->model->allow_download,
            'allow_comment' => (bool) $this->model->allow_comment,
            'uses' => (int) $this->model->uses,
            'max_uses' => $this->model->max_uses === null ? null : (int) $this->model->max_uses,
            'is_open' => $this->model->isOpen(),
            'closed_reason' => $this->model->isOpen() ? null : $this->model->closedReason(),
            'expires_at' => $this->model->expires_at?->toIso8601String(),
            'last_seen_at' => $this->model->last_seen_at?->toIso8601String(),
            'created_at' => $this->model->created_at?->toIso8601String(),
        ];
    }

    private function url(): string
    {
        $base = trim((string) config('atutu.docscan.share.link_base', ''));

        if ($base !== '') {
            return rtrim($base, '/').'/'.$this->model->token;
        }

        return rtrim((string) config('app.url'), '/').'/api/v1/docscan/links/'.$this->model->token;
    }
}
