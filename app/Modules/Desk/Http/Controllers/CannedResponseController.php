<?php

namespace App\Modules\Desk\Http\Controllers;

use App\Modules\Desk\Models\CannedResponse;
use App\Modules\Desk\Models\Thread;
use App\Modules\Desk\Services\CannedResponseService;
use App\Modules\Desk\Support\DeskPayload;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The answers the desk wrote once, and the shortcut that calls them up.
 *
 * Anyone who answers tickets may read them and may add one — a library nobody can
 * grow is a library that stops being true — but an answer only leaves under the
 * name of the person who wrote it, so editing another's needs the manage floor.
 */
class CannedResponseController extends DeskController
{
    public function __construct(private readonly CannedResponseService $responses) {}

    public function index(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);

        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'kind' => ['nullable', 'string', 'in:'.implode(',', Thread::KINDS)],
        ]);

        $rows = CannedResponse::query()
            ->with('creator.user')
            ->where('workspace_id', $workspace->id)
            ->search($this->like($validated['q'] ?? null))
            ->when(
                ($validated['kind'] ?? null) !== null,
                fn ($query) => $query->where('kind', $validated['kind']),
            )
            // The most-used answer first: what the desk reaches for is what it
            // should see, and a library is judged by the top of the list.
            ->orderByDesc('uses')
            ->orderBy('title')
            ->paginate($this->perPage($request, 100));

        return response()->json($this->page(
            $rows,
            static fn (CannedResponse $response): array => DeskPayload::cannedResponse($response),
            ['tokens' => CannedResponse::TOKENS],
        ));
    }

    public function store(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context);

        return response()->json([
            'response' => DeskPayload::cannedResponse($this->responses->save(
                $workspace,
                $this->rules($request, true),
                null,
                $context->member(),
            )),
        ], 201);
    }

    public function update(Request $request, SuiteContext $context, int $response): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, CannedResponse::class, $response, 'No such saved answer here.');

        if ($row->created_by !== null && $row->created_by !== $context->member()?->id) {
            // Somebody else's wording, which the desk may still correct.
            $this->authorize($context, SuiteAccess::ACTION_MANAGE);
        }

        return response()->json([
            'response' => DeskPayload::cannedResponse($this->responses->save(
                $workspace,
                $this->rules($request, false),
                $row,
                $context->member(),
            )),
        ]);
    }

    public function destroy(SuiteContext $context, int $response): JsonResponse
    {
        $this->authorize($context);
        $row = $this->find($context, CannedResponse::class, $response, 'No such saved answer here.');

        if ($row->created_by !== null && $row->created_by !== $context->member()?->id) {
            $this->authorize($context, SuiteAccess::ACTION_MANAGE);
        }

        $this->responses->remove($row);

        return response()->json(['removed' => true, 'title' => $row->title]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(Request $request, bool $create): array
    {
        $presence = $create ? 'required' : 'sometimes';

        return $request->validate([
            'title' => [$presence, 'string', 'min:2', 'max:120'],
            'code' => ['nullable', 'string', 'max:24'],
            'kind' => ['nullable', 'string', 'in:'.implode(',', Thread::KINDS)],
            'body' => [$presence, 'string', 'min:1', 'max:10000'],
        ], [
            // A body of nothing but spaces arrives trimmed to null, and "must be a
            // string" reads like a bug rather than an instruction.
            'body.string' => 'Write the answer, up to 10000 characters.',
            'body.min' => 'Write the answer, up to 10000 characters.',
        ]);
    }
}
