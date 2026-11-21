<?php

namespace App\Modules\Suite\Http\Controllers;

use App\Modules\Crm\Models\Activity;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Services\ActivityTrail;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuiteContext;
use App\Modules\Suite\Support\SuiteSubjects;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * One trail for the whole workspace.
 *
 * The apps write into the same activity record, so the answer to "what is owed
 * to this customer" is one list rather than four — and the list only carries the
 * rows whose owning app the reader can reach.
 */
class ActivityFeedController extends SuitePrimitiveController
{
    public function __construct(private readonly ActivityTrail $trail) {}

    public function index(Request $request, SuiteContext $context): JsonResponse
    {
        $validated = $request->validate([
            'subject' => ['nullable', 'string', SuiteSubjects::rule()],
            'id' => ['nullable', 'required_with:subject', 'integer', 'min:1'],
            'kind' => ['nullable', 'string', 'in:'.implode(',', Activity::KINDS)],
            'assigned_member_id' => ['nullable', 'integer'],
            'mine' => ['nullable', 'boolean'],
            'state' => ['nullable', 'string', 'in:open,done,overdue,all'],
            'app' => ['nullable', 'string', 'in:'.implode(',', SuiteApps::slugs())],
        ]);

        $member = $context->member();
        $token = $validated['subject'] ?? null;
        $app = $validated['app'] ?? null;

        if ($token !== null) {
            // Reading one record's trail is reading that record, so the floor
            // belongs to the app that owns it.
            $this->gate($context, $token, SuiteAccess::ACTION_READ);
            $this->subject($context, $token, (int) $validated['id']);
            $validated['subject_type'] = $token;
            $validated['subject_id'] = (int) $validated['id'];
        }

        $reachable = $this->tokensFor($member, $app);

        abort_if($reachable === [], 403, 'You cannot read that app\'s records.');

        // A flag arrives as a query string, so it is read as one rather than
        // compared to a boolean it can never be.
        if (filter_var($validated['mine'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $validated['assigned_member_id'] = (int) $member->id;
        }

        $rows = $this->trail
            ->feed($context->workspace(), $validated)
            ->where(function ($query) use ($reachable, $app): void {
                $query->whereIn('subject_type', $reachable);

                // A row older than the subject columns points at a deal or a
                // lead, which is CRM — so it belongs in the feed unless the
                // caller named a different app.
                if ($app === null) {
                    $query->orWhereNull('subject_type');
                }
            })
            ->paginate($this->perPage($request));

        return response()->json($this->page(
            $rows,
            static fn (Activity $row): array => ActivityTrail::present($row),
        ));
    }

    /**
     * What is outstanding across every app, for the workspace's home tile.
     */
    public function summary(Request $request, SuiteContext $context): JsonResponse
    {
        $validated = $request->validate([
            'within' => ['nullable', 'integer', 'between:1,5000'],
        ]);

        return response()->json(
            $this->trail->outstanding($context->workspace(), (int) ($validated['within'] ?? 1000)),
        );
    }

    /**
     * The whole trail of one record, newest first.
     */
    public function trail(Request $request, SuiteContext $context, string $subject, int $id): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'between:1,200'],
        ]);

        $workspace = $this->gate($context, $subject, SuiteAccess::ACTION_READ);
        $this->subject($context, $subject, $id);

        return response()->json([
            'subject' => ['type' => $subject, 'id' => $id, 'label' => SuiteSubjects::label($subject)],
            'data' => $this->trail
                ->about($workspace, $subject, $id, (int) ($validated['limit'] ?? 50))
                ->map(static fn (Activity $row): array => ActivityTrail::present($row))
                ->values()
                ->all(),
        ]);
    }

    public function store(Request $request, SuiteContext $context): JsonResponse
    {
        $validated = $this->rules($request, true);
        $workspace = $this->gate($context, $validated['subject']);

        $activity = $this->trail->log(
            $workspace,
            $context->member(),
            $validated['subject'],
            (int) $validated['id'],
            $validated,
        );

        return response()->json(['activity' => ActivityTrail::present($activity)], 201);
    }

    public function update(Request $request, SuiteContext $context, int $activity): JsonResponse
    {
        $row = $this->find($context, $activity);
        $workspace = $this->gate($context, $this->tokenOf($row));

        return response()->json([
            'activity' => ActivityTrail::present(
                $this->trail->update($workspace, $row, $this->rules($request, false)),
            ),
        ]);
    }

    public function complete(SuiteContext $context, int $activity): JsonResponse
    {
        $row = $this->find($context, $activity);
        $this->gate($context, $this->tokenOf($row));

        return response()->json(['activity' => ActivityTrail::present($this->trail->mark($row, true))]);
    }

    public function reopen(SuiteContext $context, int $activity): JsonResponse
    {
        $row = $this->find($context, $activity);
        $this->gate($context, $this->tokenOf($row));

        return response()->json(['activity' => ActivityTrail::present($this->trail->mark($row, false))]);
    }

    public function destroy(SuiteContext $context, int $activity): JsonResponse
    {
        $row = $this->find($context, $activity);
        $this->gate($context, $this->tokenOf($row));

        $row->delete();

        return response()->json(['removed' => (int) $row->id]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(Request $request, bool $create): array
    {
        $presence = $create ? 'required' : 'sometimes';

        return $request->validate([
            'subject' => [$presence, 'string', SuiteSubjects::rule()],
            'id' => [$presence, 'integer', 'min:1'],
            'kind' => [$presence, 'string', 'in:'.implode(',', Activity::KINDS)],
            'title' => [$presence, 'string', 'min:2', 'max:160'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'assigned_member_id' => ['nullable', 'integer'],
            'due_at' => ['nullable', 'date'],
        ]);
    }

    private function find(SuiteContext $context, int $id): Activity
    {
        $row = Activity::query()->where('workspace_id', $context->id())->whereKey($id)->first();

        abort_if($row === null, 404, 'No such activity in this workspace.');

        return $row;
    }

    /**
     * The subject an activity answers to — including the rows CRM wrote before
     * the platform layer existed.
     */
    private function tokenOf(Activity $row): string
    {
        $token = $row->subjectToken();

        abort_if($token === null, 422, 'That activity is not attached to a record yet.');

        return $token;
    }

    /**
     * The subject kinds a member may read, narrowed to one app when named.
     *
     * @return list<string>
     */
    private function tokensFor(SuiteMember $member, ?string $app): array
    {
        $wanted = $app === null
            ? SuiteApps::slugs()
            : [SuiteApps::has($app) ? $app : ''];

        $readable = array_filter(
            $wanted,
            static fn (string $name): bool => SuiteAccess::allows($member, $name, SuiteAccess::ACTION_READ),
        );

        return array_values(array_filter(
            SuiteSubjects::tokens(),
            static fn (string $token): bool => in_array(SuiteSubjects::app($token), $readable, true),
        ));
    }
}
