<?php

namespace App\Modules\Suite\Http\Controllers;

use App\Modules\Suite\Models\Tag;
use App\Modules\Suite\Services\TagService;
use App\Modules\Suite\Support\PrimitivePayload;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuiteContext;
use App\Modules\Suite\Support\SuiteSubjects;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Tags: the labels a shop gives its own work.
 *
 * The catalogue is per workspace and per app; the act of putting a label on a
 * record clears the role floor of the app that owns that record.
 */
class TagController extends SuitePrimitiveController
{
    public function __construct(private readonly TagService $tags) {}

    public function index(Request $request, SuiteContext $context): JsonResponse
    {
        $validated = $request->validate([
            'app' => ['nullable', 'string', 'in:'.implode(',', array_keys(SuiteApps::APPS))],
            'q' => ['nullable', 'string', 'max:60'],
        ]);

        // A tag catalogue belongs to the workspace, and everyone holding a seat
        // reads it; naming an app narrows the list, not the permission.
        $app = $validated['app'] ?? null;

        $workspace = $app === null
            ? $context->workspace()
            : $this->gateApp($context, $app, SuiteAccess::ACTION_READ);

        return response()->json([
            'tags' => $this->tags
                ->catalogue($workspace, $app, $validated['q'] ?? null)
                ->map(static fn (Tag $tag): array => PrimitivePayload::tag($tag))
                ->values()
                ->all(),
        ]);
    }

    public function on(Request $request, SuiteContext $context): JsonResponse
    {
        $validated = $request->validate([
            'subject' => ['required', 'string', SuiteSubjects::rule()],
            'id' => ['required', 'integer', 'min:1'],
        ]);

        $workspace = $this->gate($context, $validated['subject'], SuiteAccess::ACTION_READ);
        $this->subject($context, $validated['subject'], $validated['id']);

        return response()->json([
            'tags' => $this->tags
                ->forSubject($workspace, $validated['subject'], (int) $validated['id'])
                ->map(static fn (Tag $tag): array => PrimitivePayload::tag($tag))
                ->values()
                ->all(),
        ]);
    }

    public function store(Request $request, SuiteContext $context): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:1', 'max:60'],
            'app' => ['nullable', 'string', 'in:'.implode(',', array_keys(SuiteApps::APPS))],
        ]);

        $workspace = $context->workspace();
        $context->require(
            (string) ($validated['app'] ?? SuiteApps::BOOKS),
            SuiteAccess::ACTION_WRITE,
        );

        $tag = $this->tags->ensure($workspace, $validated['name'], $validated['app'] ?? null);

        return response()->json(['tag' => PrimitivePayload::tag($tag)], 201);
    }

    public function attach(Request $request, SuiteContext $context, int $tag): JsonResponse
    {
        $validated = $request->validate([
            'subject' => ['required', 'string', SuiteSubjects::rule()],
            'id' => ['required', 'integer', 'min:1'],
        ]);

        $workspace = $this->gate($context, $validated['subject']);
        $row = $this->find($context, $tag);

        $this->tags->attach($workspace, $validated['subject'], (int) $validated['id'], (string) $row->name, $context->member());

        return response()->json([
            'tag' => PrimitivePayload::tag($row->fresh()),
            'subject' => ['type' => $validated['subject'], 'id' => (int) $validated['id']],
        ], 201);
    }

    public function detach(SuiteContext $context, int $tag, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'subject' => ['required', 'string', SuiteSubjects::rule()],
            'id' => ['required', 'integer', 'min:1'],
        ]);

        $workspace = $this->gate($context, $validated['subject']);
        $row = $this->find($context, $tag);

        return response()->json([
            'removed' => $this->tags->detach(
                $workspace,
                $validated['subject'],
                (int) $validated['id'],
                (int) $row->id,
            ),
        ]);
    }

    public function update(Request $request, SuiteContext $context, int $tag): JsonResponse
    {
        $row = $this->find($context, $tag);
        $workspace = $this->gateApp($context, $this->appOf($row), SuiteAccess::ACTION_WRITE);

        $validated = $request->validate(['name' => ['required', 'string', 'min:1', 'max:60']]);

        return response()->json(['tag' => PrimitivePayload::tag($this->tags->rename($workspace, $row, $validated['name']))]);
    }

    public function destroy(SuiteContext $context, int $tag): JsonResponse
    {
        $row = $this->find($context, $tag);
        $workspace = $this->gateApp($context, $this->appOf($row), SuiteAccess::ACTION_MANAGE);

        $this->tags->retire($workspace, $row);

        return response()->json(['removed' => (int) $row->id]);
    }

    private function find(SuiteContext $context, int $id): Tag
    {
        $row = Tag::query()->where('workspace_id', $context->id())->whereKey($id)->first();

        abort_if($row === null, 404, 'No such tag in this workspace.');

        return $row;
    }

    /**
     * A tag inherits the app it first labelled something in; one defined before
     * it was used is managed by whoever can manage anything here.
     */
    private function appOf(Tag $tag): string
    {
        $app = (string) $tag->app;

        return $app === '' ? SuiteApps::BOOKS : $app;
    }
}
