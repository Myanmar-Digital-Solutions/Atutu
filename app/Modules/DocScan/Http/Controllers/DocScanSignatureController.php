<?php

namespace App\Modules\DocScan\Http\Controllers;

use App\Modules\DocScan\Http\Resources\DocScanSignatureResource;
use App\Modules\DocScan\Models\DocScanSignature;
use App\Modules\DocScan\Support\DocScanService;
use App\Modules\DocScan\Support\DocScanStorage;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The signature pad, stored server-side so it survives a lost phone.
 *
 * A signature that only lives in one handset's cache cannot be placed on a document from the
 * tablet at the office, and it disappears exactly when the member most needs to sign something.
 * The image is served through this API rather than a stored path for the same reason pages are:
 * it is a person's name written by hand.
 */
class DocScanSignatureController extends DocScanBaseController
{
    public function __construct(
        private readonly DocScanService $service,
        private readonly DocScanStorage $storage,
    ) {}

    /**
     * GET /docscan/signatures
     */
    public function index(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);

        return response()->json([
            'data' => DocScanSignature::query()->for($viewer)
                ->orderByDesc('is_default')
                ->orderByDesc('updated_at')
                ->get()
                ->map(fn (DocScanSignature $signature): array => (new DocScanSignatureResource($signature))->toArray($request))
                ->values()
                ->all(),
        ]);
    }

    /**
     * POST /docscan/signatures
     *
     * `image` is the drawn pad exported as PNG, a photo of a signed paper, or a typed name
     * rendered on the handset. The server only keeps the bytes it is sent, plus the ink colour
     * the pad used, so re-colouring later is a redraw on the phone rather than a tint here.
     */
    public function store(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);

        $data = $request->validate([
            'image' => ['required', 'file', 'image', 'max:4096'],
            'name' => ['nullable', 'string', 'max:80'],
            'ink_color' => ['nullable', 'string', 'max:16'],
            'created_from' => ['nullable', 'string'],
        ]);

        $signature = $this->service->saveSignature($viewer, $data['image'], $data);

        return response()->json(['data' => (new DocScanSignatureResource($signature))->toArray($request)], 201);
    }

    /**
     * PATCH /docscan/signatures/{signature}
     *
     * Renaming and choosing the default. The pixels are immutable on purpose: an edit that
     * quietly replaced the drawing would change what every already-stamped page claims the
     * member signed.
     */
    public function update(Request $request, DocScanSignature $signature): JsonResponse
    {
        $viewer = $this->viewer($request);
        $this->owning($signature, $viewer);

        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:80'],
            'ink_color' => ['nullable', 'string', 'max:16'],
            'is_default' => ['nullable', 'boolean'],
        ]);

        if (array_key_exists('name', $data)) {
            $name = Str::limit(trim((string) $data['name']), 80, '');

            if ($name !== '') {
                $signature->name = $name;
            }
        }

        if (! empty($data['ink_color'])) {
            $signature->ink_color = (string) $data['ink_color'];
        }

        if ($request->boolean('is_default')) {
            DocScanSignature::query()->for($viewer)->where('id', '!=', $signature->id)->update(['is_default' => false]);
            $signature->is_default = true;
        }

        $signature->save();

        return response()->json(['data' => (new DocScanSignatureResource($signature))->toArray($request)]);
    }

    /**
     * DELETE /docscan/signatures/{signature}
     *
     * Pages that were stamped keep the pixels they were given — the stamp was baked into the
     * rendered image, so removing the source cannot un-sign a contract that already left.
     */
    public function destroy(Request $request, DocScanSignature $signature): JsonResponse
    {
        $viewer = $this->viewer($request);
        $this->owning($signature, $viewer);

        $id = (int) $signature->id;
        $this->service->deleteSignature($signature);

        return response()->json(['deleted' => true, 'id' => $id]);
    }

    /**
     * GET /docscan/signatures/{signature}/image
     */
    public function image(Request $request, DocScanSignature $signature)
    {
        $viewer = $this->viewer($request);
        $this->owning($signature, $viewer);

        $bytes = $this->storage->get((string) $signature->path);

        abort_if($bytes === null, 404, 'That signature has no image on this server.');

        return response($bytes, 200, [
            'Content-Type' => $signature->mime ?: 'image/png',
            'Content-Disposition' => 'inline; filename="signature-'.$signature->id
                .'.'.$this->storage->extension($signature->mime ?: 'image/png').'"',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    private function owning(DocScanSignature $signature, User $viewer): void
    {
        abort_if((int) $signature->user_id !== (int) $viewer->id, 404, 'That signature is not yours.');
    }
}
