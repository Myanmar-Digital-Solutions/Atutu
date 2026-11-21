<?php

namespace App\Modules\Crm\Http\Controllers;

use App\Modules\Crm\Services\LeadConfigService;
use App\Modules\Crm\Services\LeadDuplicateService;
use App\Modules\Crm\Services\LeadService;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuitePortal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Web-to-lead: the form on a shop's own page that files a stranger.
 *
 * A public form writes into a workspace nobody on the street can see, so three
 * things hold it down. The door is switched on per workspace and answers 404
 * until it is. Submissions are counted per address. And the answer is always the
 * same sentence — whether this is the first time we have heard from that address
 * or the fifth, the form cannot be used to ask who is already in a pipeline.
 */
class WebToLeadController extends CrmController
{
    /** The source a form on the shop's own website is. */
    private const SOURCE = 'website';

    public function __construct(
        private readonly LeadService $leads,
        private readonly LeadConfigService $config,
        private readonly LeadDuplicateService $duplicates,
    ) {}

    public function store(Request $request): JsonResponse
    {
        SuitePortal::rejectBots($request);

        $workspace = SuitePortal::workspace($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:160'],
            'company' => ['nullable', 'string', 'max:160'],
            'email' => ['nullable', 'required_without:phone', 'email:rfc', 'max:160'],
            'phone' => ['nullable', 'required_without:email', 'string', 'max:40'],
            'industry' => ['nullable', 'string', 'max:80'],
            'message' => ['nullable', 'string', 'max:2000'],
        ]);

        // Somebody who has written before is not filed twice. The writer is told
        // the same thing either way; only the workspace's own screens can show
        // that the message landed on an existing lead.
        if ($this->duplicates->candidates($workspace, $validated)->isNotEmpty()) {
            return response()->json(['received' => true], 201);
        }

        $this->leads->save($workspace, [
            'name' => $validated['name'],
            'company' => $validated['company'] ?? null,
            'email' => $validated['email'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'industry' => $validated['industry'] ?? null,
            'notes' => $this->notes($workspace, $validated),
            'source' => $this->source($workspace),
            'owner_member_id' => $this->owner($workspace),
        ], null, null);

        return response()->json(['received' => true], 201);
    }

    /**
     * A workspace that retires `website` still gets its leads stamped with where
     * they came from: the first source it does keep switched on.
     */
    private function source(SuiteWorkspace $workspace): string
    {
        $keys = $this->config->keys($workspace, LeadConfigService::SOURCE);

        return in_array(self::SOURCE, $keys, true) ? self::SOURCE : (string) ($keys[0] ?? 'other');
    }

    /**
     * The seat a public form hands its leads to, when the workspace named one.
     *
     * A retired or misspelled seat is no reason to lose a stranger's message, so
     * an answer that is not an active member leaves the lead for the team to pick
     * up — which is what a queue is for.
     */
    private function owner(SuiteWorkspace $workspace): ?int
    {
        $id = (int) SuitePortal::setting($workspace, 'crm', 'web_to_lead_owner', 0);

        if ($id <= 0) {
            return null;
        }

        $member = SuiteMember::query()
            ->where('workspace_id', $workspace->id)
            ->whereKey($id)
            ->where('status', SuiteMember::STATUS_ACTIVE)
            ->first();

        return $member === null ? null : (int) $member->id;
    }

    /**
     * The message arrives as a note, credited to the form it came through.
     *
     * @param  array<string, mixed>  $validated
     */
    private function notes(SuiteWorkspace $workspace, array $validated): string
    {
        return trim(sprintf(
            "%s\n\nFiled from %s's public form.",
            trim((string) ($validated['message'] ?? '')),
            $workspace->name,
        ));
    }
}
