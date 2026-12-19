<?php

namespace App\Modules\Cloud\Http\Controllers;

use App\Modules\Cloud\Models\CloudFile;
use App\Modules\Cloud\Models\CloudFolder;
use App\Modules\Cloud\Services\CloudFileService;
use App\Modules\Cloud\Services\CloudQuotaService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Folders inside one locker.
 *
 * A folder is a name, not a permission: the locker belongs to one member, so there is
 * nothing to grant per directory and nothing to share. Deleting one moves its files up
 * a level instead of taking their bytes, because removing a label is not a request to
 * lose a file.
 */
class CloudFolderController extends Controller
{
    public function index(Request $request, CloudFileService $files): JsonResponse
    {
        return response()->json(['data' => $files->folderTree($this->user($request))]);
    }

    public function store(Request $request, CloudFileService $files): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'parent_id' => ['nullable', 'integer', 'exists:cloud_folders,id'],
        ]);

        $folder = $files->createFolder(
            $this->user($request),
            (string) $validated['name'],
            isset($validated['parent_id']) ? (int) $validated['parent_id'] : null,
        );

        return response()->json(['data' => $this->payload($folder)], 201);
    }

    public function update(Request $request, CloudFileService $files, int $folder): JsonResponse
    {
        $user = $this->user($request);
        $row = $files->folderOrFail($user, $folder);
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:80'],
            'parent_id' => ['sometimes', 'nullable', 'integer', 'exists:cloud_folders,id'],
        ]);

        if (! empty($validated['name'])) {
            $row = $files->renameFolder($user, $row, (string) $validated['name']);
        }

        if (array_key_exists('parent_id', $validated)) {
            $row = $files->moveFolder($user, $row, $validated['parent_id'] === null ? null : (int) $validated['parent_id']);
        }

        return response()->json(['data' => $this->payload($row->refresh())]);
    }

    public function destroy(
        Request $request,
        CloudFileService $files,
        CloudQuotaService $quota,
        int $folder,
    ): JsonResponse {
        $user = $this->user($request);
        $result = $files->deleteFolder($user, $files->folderOrFail($user, $folder));

        return response()->json(['data' => ['deleted' => true, 'files' => $result['files'], 'folders' => $result['folders']] + $quota->status($user)]);
    }

    /**
     * One folder, one shape. The tree and the file page both answer a node with its
     * file count and bytes, so a create or a rename must carry the same two figures
     * rather than a row the screen reads as an empty folder until the next refresh.
     *
     * @return array<string, mixed>
     */
    private function payload(CloudFolder $folder): array
    {
        $held = CloudFile::query()
            ->where('folder_id', $folder->id)
            ->whereIn('status', CloudFile::COUNTED_STATUSES)
            ->selectRaw('count(*) as files, coalesce(sum(bytes), 0) as bytes')
            ->first();

        return [
            'id' => (int) $folder->id,
            'name' => $folder->name,
            'parent_id' => $folder->parent_id === null ? null : (int) $folder->parent_id,
            'files' => (int) ($held->files ?? 0),
            'bytes' => (int) ($held->bytes ?? 0),
            'created_at' => $folder->created_at?->toIso8601String(),
        ];
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        abort_if($user === null, 401, 'Sign in to use cloud storage.');

        return $user;
    }
}
