<?php

namespace App\Modules\Cloud\Http\Resources;

use App\Modules\Cloud\Models\CloudFile;
use App\Modules\Cloud\Support\CloudStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A locker row as the client sees it.
 *
 * The path and disk never leave the server — `CloudFile::$hidden` keeps them out of any
 * accidental serialisation, and this shape decides what a client is actually owed: the
 * size, the origin, and either a signed URL or the endpoint that streams the bytes.
 *
 * @mixin CloudFile
 */
class CloudFileResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $minutes = max(1, (int) config('atutu.cloud.url_minutes', 20));
        $readable = $this->isReadable();

        return [
            'id' => (int) $this->id,
            'name' => $this->name,
            'kind' => $this->kind,
            'mime' => $this->mime,
            'bytes' => (int) $this->bytes,
            'occupies_bytes' => $this->occupies(),
            'sha256' => $this->sha256,
            'source' => $this->source,
            'source_type' => $this->source_type,
            'source_id' => $this->source_id === null ? null : (int) $this->source_id,
            'folder_id' => $this->folder_id === null ? null : (int) $this->folder_id,
            'status' => $this->status,
            'is_favorite' => (bool) $this->is_favorite,
            'access_count' => (int) $this->access_count,
            'readable' => $readable,
            'direct_url' => $readable ? app(CloudStorage::class)->url($this->path, $minutes) : null,
            // Relative to whichever API root the client is talking to (`/api` or
            // `/api/v1`), because the locker is reachable through both and an absolute
            // URL baked here would outlive the request that knows the answer.
            'download_path' => 'cloud/files/'.(int) $this->id.'/download',
            'trashed_at' => $this->trashed_at?->toIso8601String(),
            'locked_at' => $this->locked_at?->toIso8601String(),
            'purged_at' => $this->purged_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
