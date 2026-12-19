<?php

namespace App\Modules\DocScan\Http\Controllers;

use App\Modules\DocScan\Http\Resources\DocScanFolderResource;
use App\Modules\DocScan\Models\DocScanDocument;
use App\Modules\DocScan\Models\DocScanFolder;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The shelves in the library.
 *
 * Folders are one level deep in practice and allowed deeper in the schema: the mobile browser
 * shows a flat list of shelves with a parent chip, and a tree three levels down is how a
 * member loses a document rather than how they find one.
 */
class DocScanFolderController extends DocScanBaseController
{
    /**
     * GET /docscan/folders
     *
     * Every folder carries its own document count because the library screen shows "Contracts
     * (12)"; a client that counted them itself would need a request per shelf.
     */
    public function index(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);

        $folders = DocScanFolder::query()
            ->for($viewer)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $counts = DocScanDocument::query()
            ->for($viewer)
            ->where('status', '!=', DocScanDocument::STATUS_ARCHIVED)
            ->whereNotNull('folder_id')
            ->selectRaw('folder_id, count(*) as aggregate')
            ->groupBy('folder_id')
            ->pluck('aggregate', 'folder_id');

        return response()->json([
            'data' => $folders
                ->map(fn (DocScanFolder $folder): array => (new DocScanFolderResource($folder, (int) ($counts[$folder->id] ?? 0)))->toArray($request))
                ->values()
                ->all(),
            'unfiled' => DocScanDocument::query()->for($viewer)
                ->where('status', '!=', DocScanDocument::STATUS_ARCHIVED)
                ->whereNull('folder_id')
                ->count(),
        ]);
    }

    /**
     * POST /docscan/folders
     */
    public function store(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $data = $this->validated($request);
        $data['name'] = Str::limit(trim((string) $data['name']), 80, '') ?: 'Untitled folder';

        // A shelf must sit on a shelf the caller owns, or a member could grow a branch inside
        // somebody else's filing cabinet and see its name in the tree.
        if (! empty($data['parent_id'])) {
            $data['parent_id'] = (int) DocScanFolder::query()->for($viewer)->findOrFail((int) $data['parent_id'])->id;
        } else {
            $data['parent_id'] = null;
        }

        $folder = DocScanFolder::create($data + ['user_id' => $viewer->id]);

        return response()->json(['data' => (new DocScanFolderResource($folder, 0))->toArray($request)], 201);
    }

    /**
     * PATCH /docscan/folders/{folder}
     *
     * Renaming, recolouring and re-ordering. Moving a shelf into another shelf is refused: the
     * count in `index` is not recursive, so a nested folder would report fewer documents than
     * the member can see inside it.
     */
    public function update(Request $request, DocScanFolder $folder): JsonResponse
    {
        $viewer = $this->viewer($request);
        $this->owning($folder, $viewer);

        $data = $this->validated($request);
        unset($data['parent_id']);

        if (isset($data['name'])) {
            $data['name'] = Str::limit(trim((string) $data['name']), 80, '');

            if ($data['name'] === '') {
                unset($data['name']);
            }
        }

        if ($data !== []) {
            $folder->forceFill($data)->save();
        }

        $count = DocScanDocument::query()->for($viewer)
            ->where('folder_id', $folder->id)
            ->where('status', '!=', DocScanDocument::STATUS_ARCHIVED)
            ->count();

        return response()->json(['data' => (new DocScanFolderResource($folder, $count))->toArray($request)]);
    }

    /**
     * DELETE /docscan/folders/{folder}
     *
     * The shelf goes, the papers stay. `folder_id` is nullOnDelete, so a member who deletes a
     * folder by accident loses a label rather than a contract.
     */
    public function destroy(Request $request, DocScanFolder $folder): JsonResponse
    {
        $viewer = $this->viewer($request);
        $this->owning($folder, $viewer);

        $id = (int) $folder->id;
        $moved = DocScanDocument::query()->for($viewer)->where('folder_id', $id)->count();
        $folder->delete();

        return response()->json(['deleted' => true, 'id' => $id, 'documents_unfiled' => $moved]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['sometimes', 'string', 'max:80'],
            'color' => ['nullable', 'string', 'max:16'],
            'parent_id' => ['nullable', 'integer'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
            'is_active' => ['nullable', 'boolean'],
        ]) + ['name' => 'Untitled folder'];
    }

    private function owning(DocScanFolder $folder, User $viewer): void
    {
        abort_if((int) $folder->user_id !== (int) $viewer->id, 404, 'That folder is not yours.');
    }
}
