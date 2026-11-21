<?php

namespace App\Modules\Suite\Http\Controllers;

use App\Modules\Suite\Models\Attachment;
use App\Modules\Suite\Services\AttachmentService;
use App\Modules\Suite\Support\PrimitivePayload;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use App\Modules\Suite\Support\SuiteSubjects;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The files a workspace keeps against its records.
 *
 * `subject` and `id` name the record the file belongs to; the app that owns that
 * subject decides whose role floor a write clears. The path on the disk is never
 * in a response — a download is re-authorized every time, so a URL that leaves
 * the workspace stops working with the seat that held it.
 */
class AttachmentController extends SuitePrimitiveController
{
    public function __construct(private readonly AttachmentService $files) {}

    public function index(Request $request, SuiteContext $context): JsonResponse
    {
        $validated = $request->validate([
            'subject' => ['required', 'string', SuiteSubjects::rule()],
            'id' => ['required', 'integer', 'min:1'],
        ]);

        $workspace = $this->gate($context, $validated['subject'], SuiteAccess::ACTION_READ);
        $this->subject($context, $validated['subject'], $validated['id']);

        return response()->json([
            'attachments' => $this->files
                ->forSubject($workspace, $validated['subject'], (int) $validated['id'])
                ->map(static fn (Attachment $row): array => PrimitivePayload::attachment($row))
                ->values()
                ->all(),
            'limits' => [
                'max_per_subject' => (int) config('atutu.suite.attachments.max_per_subject', 20),
                'disk' => $this->files->disk(),
            ],
        ]);
    }

    public function store(Request $request, SuiteContext $context): JsonResponse
    {
        $validated = $request->validate([
            'subject' => ['required', 'string', SuiteSubjects::rule()],
            'id' => ['required', 'integer', 'min:1'],
            'file' => ['required', 'file'],
        ]);

        $workspace = $this->gate($context, $validated['subject']);

        $attachment = $this->files->store(
            $workspace,
            $validated['subject'],
            (int) $validated['id'],
            $request->file('file'),
            $context->member(),
        );

        return response()->json([
            'attachment' => PrimitivePayload::attachment($attachment->load('uploader.user')),
        ], 201);
    }

    public function file(SuiteContext $context, int $attachment): StreamedResponse
    {
        $row = $this->find($context, $attachment);

        $this->gate($context, (string) $row->subject_type, SuiteAccess::ACTION_READ);

        return $this->files->download($row);
    }

    public function destroy(SuiteContext $context, int $attachment): JsonResponse
    {
        $row = $this->find($context, $attachment);

        $workspace = $this->gate($context, (string) $row->subject_type);

        $this->files->delete($row);

        return response()->json([
            'removed' => (int) $row->id,
            'subject' => ['type' => $row->subject_type, 'id' => (int) $row->subject_id],
            'workspace_id' => (int) $workspace->id,
        ]);
    }

    private function find(SuiteContext $context, int $id): Attachment
    {
        $row = Attachment::query()
            ->where('workspace_id', $context->id())
            ->whereKey($id)
            ->first();

        abort_if($row === null, 404, 'No such file in this workspace.');

        return $row;
    }
}
