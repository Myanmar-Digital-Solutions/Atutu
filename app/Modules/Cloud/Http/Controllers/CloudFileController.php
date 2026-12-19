<?php

namespace App\Modules\Cloud\Http\Controllers;

use App\Modules\Cloud\Http\Resources\CloudFileResource;
use App\Modules\Cloud\Models\CloudFile;
use App\Modules\Cloud\Services\CloudFileService;
use App\Modules\Cloud\Services\CloudQuotaService;
use App\Modules\Cloud\Support\CloudBytes;
use App\Modules\Cloud\Support\CloudOrigins;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shared\Uploads\UploadRules;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Reading and writing one member's locker.
 *
 * Nothing here accepts a path. A file is addressed by its row id, the row is checked
 * against the requester on every call, and the bytes are read from the disk the row
 * names — so a guessed id is a 404 and a leaked URL is useless the moment the file is
 * purged. Uploads are metered from the size the disk reports, not the size the client
 * claimed, which is also why an over-allowance write is refused before anything lands.
 */
class CloudFileController extends Controller
{
    public function index(
        Request $request,
        CloudFileService $files,
        CloudQuotaService $quota,
    ): JsonResponse {
        $user = $this->user($request);
        $page = $files->paginate($user, $request->query());

        return response()->json([
            'data' => CloudFileResource::collection($page->items())->resolve($request),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
            'quota' => $quota->status($user) + ['policy' => $quota->policy()],
            'folders' => $files->folderTree($user),
        ]);
    }

    public function store(
        Request $request,
        CloudFileService $files,
        CloudQuotaService $quota,
    ): JsonResponse {
        $user = $this->user($request);
        $ceiling = max(1, (int) config('atutu.cloud.max_file_bytes', 256 * 1024 * 1024));
        $maxKb = max(1, intdiv($ceiling, 1024));

        $validated = $request->validate([
            'file' => ['required', ...UploadRules::storage($maxKb)],
            'name' => ['nullable', 'string', 'max:180'],
            'folder_id' => ['nullable', 'integer', 'exists:cloud_folders,id'],
        ], [
            // The rule's own wording names a field and a kilobyte count; a member needs
            // the size they are up against, in the unit they can picture.
            'file.max' => 'One file may be up to '.CloudBytes::format($ceiling).'.',
        ]);

        abort_unless($quota->enabled(), 423, 'Cloud storage is not available on this platform.');

        $file = $files->upload($user, $validated['file'], isset($validated['folder_id']) ? (int) $validated['folder_id'] : null, $validated['name'] ?? null);

        return response()->json(['data' => (new CloudFileResource($file))->resolve($request)], 201);
    }

    /**
     * Keep a copy of something the platform already holds, addressed by its own id.
     */
    public function save(
        Request $request,
        CloudFileService $files,
        CloudQuotaService $quota,
        AuditLogger $audit,
    ): JsonResponse {
        $user = $this->user($request);

        $validated = $request->validate([
            'type' => ['required', Rule::in(array_keys(CloudOrigins::TYPES))],
            'subject_id' => ['required', 'integer', 'min:1'],
            'name' => ['nullable', 'string', 'max:180'],
            'folder_id' => ['nullable', 'integer', 'exists:cloud_folders,id'],
        ]);

        abort_unless($quota->enabled(), 423, 'Cloud storage is not available on this platform.');

        $subject = CloudOrigins::subject($validated['type'], (int) $validated['subject_id']);

        if ($subject === null) {
            return response()->json(['message' => 'No such item to save.'], 404);
        }

        $existed = CloudFile::query()
            ->where('user_id', $user->id)
            ->where('source_type', $validated['type'])
            ->where('source_id', (int) $subject->getKey())
            ->whereIn('status', CloudFile::COUNTED_STATUSES)
            ->exists();

        $file = $files->saveSubject(
            $user,
            $subject,
            isset($validated['folder_id']) ? (int) $validated['folder_id'] : null,
            $validated['name'] ?? null,
        );

        if (! $existed) {
            $audit->log('cloud.saved', $user, $file, [
                'source' => $file->source,
                'source_type' => $file->source_type,
                'source_id' => (int) $file->source_id,
                'bytes' => (int) $file->bytes,
            ]);
        }

        return response()->json([
            'data' => (new CloudFileResource($file))->resolve($request),
            'already_saved' => $existed,
        ], $existed ? 200 : 201);
    }

    public function show(Request $request, CloudFileService $files, int $file): JsonResponse
    {
        $user = $this->user($request);
        $row = $files->fileOrFail($user, $file);

        return response()->json(['data' => (new CloudFileResource($row))->resolve($request)]);
    }

    /**
     * The bytes themselves. `preview` keeps the type inline so a player can seek it.
     */
    public function download(
        Request $request,
        CloudFileService $files,
        int $file,
    ): StreamedResponse|HttpResponse|RedirectResponse {
        $user = $this->user($request);

        return $files->response($user, $files->fileOrFail($user, $file), $request, true);
    }

    public function preview(
        Request $request,
        CloudFileService $files,
        int $file,
    ): StreamedResponse|HttpResponse|RedirectResponse {
        $user = $this->user($request);

        return $files->response($user, $files->fileOrFail($user, $file), $request, false);
    }

    public function update(
        Request $request,
        CloudFileService $files,
        int $file,
    ): JsonResponse {
        $user = $this->user($request);
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:180'],
            'folder_id' => ['sometimes', 'nullable', 'integer', 'exists:cloud_folders,id'],
            'is_favorite' => ['sometimes', 'boolean'],
        ]);

        $row = $files->fileOrFail($user, $file);

        if (array_key_exists('is_favorite', $validated)) {
            $row = $files->setFavorite($user, $row, (bool) $validated['is_favorite']);
        }

        if (! empty($validated['name'])) {
            $row = $files->rename($user, $row, (string) $validated['name']);
        }

        if (array_key_exists('folder_id', $validated)) {
            $row = $files->move($user, $row, $validated['folder_id'] === null ? null : (int) $validated['folder_id']);
        }

        return response()->json(['data' => (new CloudFileResource($row->refresh()))->resolve($request)]);
    }

    public function trash(Request $request, CloudFileService $files, int $file): JsonResponse
    {
        $user = $this->user($request);
        $row = $files->trash($user, $files->fileOrFail($user, $file));

        return response()->json(['data' => (new CloudFileResource($row))->resolve($request)]);
    }

    public function restore(Request $request, CloudFileService $files, int $file): JsonResponse
    {
        $user = $this->user($request);
        $row = $files->restore($user, $files->fileOrFail($user, $file));

        return response()->json(['data' => (new CloudFileResource($row))->resolve($request)]);
    }

    /**
     * Remove a file and give the space back now rather than at the end of the trash
     * window — the one action a member takes while over allowance that helps them.
     */
    public function destroy(
        Request $request,
        CloudFileService $files,
        CloudQuotaService $quota,
        AuditLogger $audit,
        int $file,
    ): JsonResponse {
        $user = $this->user($request);
        $row = $files->fileOrFail($user, $file);
        $bytes = $row->occupies();

        $files->destroy($user, $row);

        $audit->log('cloud.file_purged', $user, $row, ['bytes' => $bytes]);

        return response()->json(['data' => ['deleted' => true, 'freed_bytes' => $bytes] + $quota->status($user)]);
    }

    public function emptyTrash(
        Request $request,
        CloudFileService $files,
        CloudQuotaService $quota,
        AuditLogger $audit,
    ): JsonResponse {
        $user = $this->user($request);
        $result = $files->emptyTrash($user);

        $audit->log('cloud.trash_emptied', $user, null, $result);

        return response()->json(['data' => $result + $quota->status($user)]);
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        abort_if($user === null, 401, 'Sign in to use cloud storage.');

        return $user;
    }
}
