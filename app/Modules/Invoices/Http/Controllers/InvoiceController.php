<?php

namespace App\Modules\Invoices\Http\Controllers;

use App\Modules\Invoices\Services\InvoiceService;
use App\Modules\Invoices\Support\InvoiceDocument;
use App\Modules\Invoices\Support\InvoicePdf;
use App\Modules\Invoices\Support\InvoiceRegistry;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class InvoiceController extends Controller
{
    public function __construct(
        private readonly InvoiceService $invoices,
        private readonly InvoiceRegistry $registry,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'service' => ['nullable', 'string', Rule::in(array_keys($this->registry->all()))],
            'status' => ['nullable', 'string', Rule::in(array_keys(InvoiceDocument::STATUS_LABELS))],
            'q' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        if (! isset($validated['per_page']) && isset($validated['limit'])) {
            $validated['per_page'] = (int) $validated['limit'];
        }

        return response()->json($this->invoices->list($request->user(), $validated));
    }

    public function show(Request $request, string $service, string $id): JsonResponse
    {
        return response()->json([
            'data' => $this->documentOrFail($request, $service, $id)->toArray(),
        ]);
    }

    public function document(Request $request, string $service, string $id): View
    {
        return view('invoices.document', [
            'document' => $this->documentOrFail($request, $service, $id),
        ]);
    }

    public function pdf(Request $request, string $service, string $id): Response
    {
        $document = $this->documentOrFail($request, $service, $id);
        $filename = Str::slug($service.'-'.$document->number).'.pdf';
        $disposition = $request->boolean('download') ? 'attachment' : 'inline';

        return response(InvoicePdf::render($document), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition.'; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function email(Request $request, string $service, string $id): JsonResponse
    {
        $document = $this->documentOrFail($request, $service, $id);
        $user = $request->user();

        if (trim((string) $user->email) === '') {
            throw ValidationException::withMessages([
                'email' => 'Add an email address to your account before emailing receipts.',
            ]);
        }

        $recipient = $this->invoices->email($user, $document);

        return response()->json([
            'data' => [
                'sent' => true,
                'to' => $recipient,
                'invoice' => $document->toArray(),
            ],
        ]);
    }

    private function documentOrFail(Request $request, string $service, string $id): InvoiceDocument
    {
        $document = $this->invoices->find($request->user(), $service, $id);

        abort_if($document === null, 404, 'Invoice not found.');

        return $document;
    }
}
