<?php

namespace App\Modules\DocScan\Http\Controllers;

use App\Modules\DocScan\Http\Resources\DocScanExportResource;
use App\Modules\DocScan\Models\DocScanDocument;
use App\Modules\DocScan\Models\DocScanExport;
use App\Modules\DocScan\Support\DocScanExportService;
use App\Modules\DocScan\Support\DocScanQuotas;
use App\Modules\DocScan\Support\DocScanStorage;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Turning scans into a file a member can hand to somebody.
 *
 * An export is a row plus bytes, not a byte-stream pasted into a response: a member who
 * downloads a PDF, then shares it, then downloads it again should get the same file, and a
 * ten-page contract assembled at 2 a.m. should not be assembled twice because the app retried.
 * The service reuses the last build when nothing changed, and these endpoints keep the rows so
 * that decision is visible rather than magical.
 */
class DocScanExportController extends DocScanBaseController
{
    public function __construct(
        private readonly DocScanExportService $exports,
        private readonly DocScanQuotas $quotas,
        private readonly DocScanStorage $storage,
    ) {}

    /**
     * POST /docscan/documents/{document}/exports
     *
     * `kind` is pdf, jpeg (page one only), txt (needs extraction first) or zip (every page as
     * its own image). A failed build answers 500 with the reason in the payload rather than a
     * half-written file.
     */
    public function store(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $document = $this->document($request, $viewer);
        $this->guardReadable($document, $viewer);

        $data = $request->validate([
            'kind' => ['required', 'string', 'in:'.implode(',', DocScanExport::KINDS)],
            'rotate' => ['nullable', 'integer'],
        ]);

        $export = $this->exports->build($document, (string) $data['kind'], [
            'rotate' => ((int) ($data['rotate'] ?? 0)) % 360,
        ]);

        return response()->json(['data' => (new DocScanExportResource($export))->toArray($request)], 201);
    }

    /**
     * GET /docscan/documents/{document}/exports
     */
    public function index(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $document = $this->document($request, $viewer);

        return response()->json([
            'data' => $document->exports()->latest('id')->limit(20)->get()
                ->map(fn (DocScanExport $export): array => (new DocScanExportResource($export))->toArray($request))
                ->values()
                ->all(),
        ]);
    }

    /**
     * GET /docscan/exports/{export}/download
     *
     * `attachment`, so the browser saves it instead of opening a copy the member then cannot
     * find. The filename carries the document title because it is what the member will look for
     * in their downloads folder five minutes later.
     */
    public function download(Request $request, DocScanExport $export): Response
    {
        $viewer = $this->viewer($request);
        $this->owning($export, $viewer);

        $bytes = $this->storage->get((string) $export->path);

        abort_if(! $export->isReadable() || $bytes === null, 404, 'That file is no longer on this server. Build it again.');

        return response($bytes, 200, [
            'Content-Type' => (string) $export->mime,
            'Content-Disposition' => 'attachment; filename="'.$this->safeName((string) $export->filename).'"',
            'Content-Length' => (string) strlen($bytes),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * DELETE /docscan/exports/{export}
     */
    public function destroy(Request $request, DocScanExport $export): JsonResponse
    {
        $viewer = $this->viewer($request);
        $this->owning($export, $viewer);

        $id = (int) $export->id;
        $this->storage->delete($export->path);
        $export->delete();

        return response()->json(['deleted' => true, 'id' => $id]);
    }

    /**
     * POST /docscan/exports/bundle
     *
     * The "batch download" line: several scans as one zip, each document its own PDF inside.
     * Streamed rather than stored, because a bundle spans documents and an export row belongs to
     * exactly one — a row without a document would never be cleaned up. Documents the caller
     * cannot see are dropped and counted in the header so the member learns something was missing
     * instead of getting a quiet, smaller archive.
     */
    public function bundle(Request $request): Response|StreamedResponse
    {
        $viewer = $this->viewer($request);

        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.max(1, (int) config('atutu.docscan.export.batch_max', 25))],
            'ids.*' => ['integer', 'min:1'],
            'label' => ['nullable', 'string', 'max:60'],
        ]);

        abort_if(! $this->quotas->limits($viewer)['batch_export'], 403, 'Bulk downloads are part of the premium scanner.');

        $documents = DocScanDocument::query()->for($viewer)->whereIn('id', $data['ids'])->orderBy('title')->get();

        abort_if($documents->isEmpty(), 404, 'None of those scans are in your library.');

        $bundle = $this->exports->bundle($documents, (string) ($data['label'] ?? 'scans'));

        abort_if($bundle['count'] === 0, 422, 'Nothing could be assembled. Each scan needs at least one page.');

        return response($bundle['bytes'], 200, [
            'Content-Type' => $bundle['mime'],
            'Content-Disposition' => 'attachment; filename="'.$this->safeName($bundle['filename']).'"',
            'Content-Length' => (string) strlen($bundle['bytes']),
            'X-Bundled-Documents' => (string) $bundle['count'],
            'X-Skipped-Documents' => (string) $bundle['skipped'],
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * An export is a copy of somebody's document, so only the document's owner may take it.
     */
    private function owning(DocScanExport $export, User $viewer): void
    {
        abort_if((int) $export->user_id !== (int) $viewer->id, 404, 'That file is not yours.');
    }

    private function guardReadable(DocScanDocument $document, User $viewer): void
    {
        abort_if(! $this->maySeePages($document, $viewer), 403, 'Enter the passcode before exporting this scan.');
    }

    private function safeName(string $filename): string
    {
        $clean = preg_replace('/[^\w.\-]+/u', '-', $filename) ?? 'scan';

        return trim($clean, '-') ?: 'scan.zip';
    }
}
