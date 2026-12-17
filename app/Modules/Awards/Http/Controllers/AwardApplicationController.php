<?php

namespace App\Modules\Awards\Http\Controllers;

use App\Modules\Awards\Models\AwardApplication;
use App\Modules\Awards\Models\AwardApplicationDocument;
use App\Modules\Awards\Models\AwardApplicationEvent;
use App\Modules\Awards\Models\AwardCategory;
use App\Modules\Awards\Models\AwardEdition;
use App\Modules\Awards\Models\AwardRecognition;
use App\Modules\Awards\Services\ApplicationProcessingService;
use App\Modules\Awards\Services\ApplicationValidator;
use App\Modules\Awards\Services\AwardApplicationService;
use App\Modules\Awards\Services\EligibilityService;
use App\Modules\Awards\Support\ApplicationFields;
use App\Modules\Awards\Support\ApplicationReasons;
use App\Modules\Awards\Support\AwardApplicationMedia;
use App\Modules\Awards\Support\AwardVerticals;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * The member's side of the awards pipeline: file an entry, watch it move, and read the
 * reason wherever a reason is owed.
 *
 * Two rules shape every response here. Nothing a member is entitled to know is withheld —
 * the stage, the reviewer's code, the eligibility line that caught them and the exact
 * processing step that failed are all in the payload, because a queue nobody can see into
 * is indistinguishable from a queue nobody is working. And nothing a member has not earned
 * is shown — a verdict on a ceremony still in its sealed phase is not surfaced early, and
 * evidence is streamed from an authorised route rather than a guessable path.
 */
class AwardApplicationController extends Controller
{
    public function __construct(
        private readonly AwardApplicationService $applications,
        private readonly ApplicationProcessingService $processing,
        private readonly ApplicationValidator $guard,
        private readonly EligibilityService $eligibility,
        private readonly AwardVerticals $verticals,
        private readonly AwardApplicationMedia $media,
    ) {}

    /**
     * Everything a form needs before a member types: which verticals are wired, which
     * categories are open, what each one asks for, and where the member stands against
     * the ceilings. One read, because a form that needs four calls to render is a form
     * that shows a spinner where its rules should be.
     */
    public function meta(Request $request): JsonResponse
    {
        $user = $request->user();

        $categories = AwardCategory::query()
            ->with('edition')
            ->whereHas('edition', fn (Builder $query) => $query->whereIn('status', [
                AwardEdition::STATUS_DRAFT,
                AwardEdition::STATUS_NOMINATING,
                AwardEdition::STATUS_VOTING,
                AwardEdition::STATUS_SEALED,
            ]))
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->filter(fn (AwardCategory $category): bool => $category->applicationsOpen() && $category->isPublished())
            ->values();

        return response()->json([
            'data' => [
                'verticals' => $this->verticals->labels(),
                'entry_types' => [
                    AwardApplication::ENTRY_SELF => 'Enter yourself or your own work.',
                    AwardApplication::ENTRY_NOMINEE => 'Suggest somebody else; the crowd backs one entry per member.',
                ],
                'reasons' => ApplicationReasons::all(),
                'quota' => $this->guard->quota($user),
                'categories' => $categories->map(fn (AwardCategory $category): array => [
                    'id' => (int) $category->id,
                    'slug' => $category->slug,
                    'name' => $category->name,
                    'name_myanmar' => $category->name_myanmar,
                    'vertical' => $category->vertical,
                    'edition' => [
                        'id' => (int) $category->award_edition_id,
                        'slug' => $category->edition?->slug,
                        'title' => $category->edition?->title,
                        'year' => (int) $category->edition?->year,
                    ],
                    'accepts' => [
                        'self' => $category->acceptsEntryType(AwardApplication::ENTRY_SELF),
                        'nominee' => $category->acceptsEntryType(AwardApplication::ENTRY_NOMINEE),
                    ],
                    'closes_at' => $category->applications_end_at?->toIso8601String(),
                    'fields' => ApplicationFields::normalise((array) $category->fieldSchema()),
                    'rules' => array_values(array_map(
                        fn (array $rule): array => [
                            'key' => $rule['key'] ?? null,
                            'label' => $rule['label'] ?? ($rule['key'] ?? null),
                            'blocking' => (bool) ($rule['blocking'] ?? true),
                        ],
                        array_values($this->eligibility->rulesFor($category)),
                    )),
                    'max_nominees' => (int) $category->max_nominees,
                ])->all(),
            ],
            'meta' => [
                'currency' => (string) config('atutu.awards.currency', 'ATT'),
                'auto_approve' => (bool) config('atutu.awards.applications.auto_approve', false),
            ],
        ]);
    }

    /**
     * File an entry. Evidence travels as multipart keyed by the slot the category declares,
     * so a category that wants a streaming screenshot does not need its own endpoint.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $this->validateFiling($request);

        $application = $this->applications->submit(
            $request->user(),
            $this->filingData($validated, $request),
            $this->evidenceFiles($request),
        );

        return response()->json(['data' => $this->summarise($application, $request->user())], 201);
    }

    /**
     * My filings, with the counts a member uses to decide whether to file again.
     */
    public function mine(Request $request): JsonResponse
    {
        $user = $request->user();

        $status = $request->string('status')->toString();
        $perPage = min(max($request->integer('per_page', 15), 1), 50);

        $page = AwardApplication::query()
            ->with(['category:id,name,slug,vertical', 'edition:id,title,year,slug'])
            ->where(fn (Builder $query) => $query
                ->where('applicant_user_id', $user->id)
                ->orWhere('subject_user_id', $user->id))
            ->when(in_array($status, AwardApplication::STATUSES, true),
                fn (Builder $query) => $query->where('status', $status))
            ->when($request->filled('vertical'), fn (Builder $query) => $query->where('vertical', $request->string('vertical')->toString()))
            ->latest('id')
            ->paginate($perPage)
            ->withQueryString();

        $counts = AwardApplication::query()
            ->where(fn (Builder $query) => $query
                ->where('applicant_user_id', $user->id)
                ->orWhere('subject_user_id', $user->id))
            ->groupBy('status')
            ->selectRaw('status, COUNT(*) as aggregate')
            ->pluck('aggregate', 'status');

        return response()->json([
            'data' => $page->getCollection()->map(fn (AwardApplication $application): array => $this->summarise($application, $user))->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'counts' => [
                    'open' => (int) $counts->filter(fn (int $n, string $s): bool => in_array($s, AwardApplication::OPEN_STATUSES, true))->sum(),
                    'awaiting_review' => (int) $counts->filter(fn (int $n, string $s): bool => in_array($s, AwardApplication::AWAITING_REVIEW_STATUSES, true))->sum(),
                    'approved' => (int) ($counts[AwardApplication::STATUS_APPROVED] ?? 0),
                    'rejected' => (int) ($counts[AwardApplication::STATUS_REJECTED] ?? 0),
                    'withdrawn' => (int) ($counts[AwardApplication::STATUS_WITHDRAWN] ?? 0),
                    'by_status' => $counts->map(fn (int $n): int => (int) $n)->all(),
                ],
                'quota' => $this->guard->quota($user),
            ],
        ]);
    }

    /**
     * One filing in full: its stage, its evidence, its timeline and — once it is decided —
     * what happened after. This is the transparency screen, so it answers the questions a
     * member actually asks rather than echoing the form back at them.
     */
    public function show(Request $request, AwardApplication $application): JsonResponse
    {
        $this->authorizeView($request->user(), $application);

        $application->load([
            'category:id,name,slug,vertical,judging_mode,status',
            'edition:id,title,year,slug,status',
            'applicant:id,name,avatar_url',
            'subject:id,name,avatar_url',
            'reviewer:id,name',
            'documents',
            'events' => fn (Relation $query) => $query->orderBy('id'),
            'recognitions',
            'supports',
            'nominee:id,name,status,votes_count,subject_user_id',
        ]);

        // A member who only seconded this entry is not its owner, so they get the count and
        // nothing about who filed it or what evidence they attached.
        $isOwner = $this->isOwner($request->user(), $application);

        if (! $isOwner) {
            $application->unsetRelation('documents');
            $application->unsetRelation('events');
        }

        // Null until somebody opens the envelope, which is exactly when a member is owed an
        // answer about winning. An approved-and-balloted entry is not yet a result.
        $isResult = filled($application->result_status);

        return response()->json([
            'data' => array_merge($this->summarise($application, $request->user()), [
                'bio' => $isOwner ? $application->bio : null,
                'city' => $isOwner ? $application->city : null,
                'representative_name' => $isOwner ? $application->representative_name : null,
                'payload' => $isOwner ? (array) $application->payload : null,
                'eligibility' => $isOwner ? [
                    'status' => $application->eligibility_status,
                    'checks' => (array) ($application->eligibility_snapshot['checks'] ?? []),
                    'failed' => (array) ($application->eligibility_snapshot['failed'] ?? []),
                    'evaluated_at' => $application->eligibility_snapshot['evaluated_at'] ?? null,
                ] : null,
                'processing' => $isOwner ? [
                    'status' => $application->processing_status,
                    'at' => $application->processed_at?->toIso8601String(),
                    'note' => $application->processing_note,
                ] : null,
                'corrections_due_at' => $application->corrections_due_at?->toIso8601String(),
                'documents' => $isOwner ? $application->documents->map(fn (AwardApplicationDocument $document): array => [
                    'id' => (int) $document->id,
                    'field' => $document->field,
                    'kind' => $document->kind,
                    'name' => $document->original_name,
                    'caption' => $document->caption,
                    'size_kb' => (int) $document->size_kb,
                    'review_state' => $document->review_state,
                    'review_note' => $document->review_note,
                    'url' => $document->kind === AwardApplicationDocument::KIND_LINK ? $document->url : route('awards.applications.evidence', $document),
                    'uploaded_at' => $document->created_at?->toIso8601String(),
                ])->values()->all() : [],
                'timeline' => $isOwner ? $application->events
                    ->filter(fn (AwardApplicationEvent $event): bool => $event->isVisibleToMember())
                    ->map(fn (AwardApplicationEvent $event): array => [
                        'id' => (int) $event->id,
                        'type' => $event->type,
                        'message' => $event->message,
                        'from' => $event->from_status,
                        'to' => $event->to_status,
                        'actor' => $event->actor_kind,
                        'at' => $event->created_at?->toIso8601String(),
                    ])->values()->all() : [],
                // The result is only a result once somebody has opened the envelope.
                'result' => $isResult ? [
                    'status' => $application->result_status,
                    'at' => $application->result_at?->toIso8601String(),
                    'is_winner' => $application->result_status === AwardApplication::RESULT_WON,
                ] : null,
                'recognitions' => $isResult ? $application->recognitions
                    ->map(fn (AwardRecognition $recognition): array => [
                        'id' => (int) $recognition->id,
                        'kind' => $recognition->kind,
                        'title' => $recognition->title,
                        'reference' => $recognition->reference_number,
                        'verification_code' => $recognition->verification_code,
                        'amount' => (int) $recognition->amount,
                        'status' => $recognition->status,
                        'issued_at' => $recognition->issued_at?->toIso8601String(),
                    ])->values()->all() : [],
                'supports_count' => (int) $application->supports_count,
                'supported_by_me' => $application->supports->contains('user_id', $request->user()->id),
                'actions' => $isOwner ? $this->actionsFor($application, $request->user()) : [],
            ]),
        ]);
    }

    /**
     * The timeline on its own, for a screen that polls the queue position without
     * re-pulling the whole filing.
     */
    public function timeline(Request $request, AwardApplication $application): JsonResponse
    {
        $this->authorizeView($request->user(), $application);

        $events = $application->events()
            ->where('type', '!=', AwardApplicationEvent::TYPE_NOTE)
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => $events->map(fn (AwardApplicationEvent $event): array => [
                'id' => (int) $event->id,
                'type' => $event->type,
                'message' => $event->message,
                'from' => $event->from_status,
                'to' => $event->to_status,
                'actor' => $event->actor_kind,
                'at' => $event->created_at?->toIso8601String(),
            ])->all(),
            'meta' => [
                'status' => $application->status,
                'processing_status' => $application->processing_status,
                'updated_at' => $application->updated_at?->toIso8601String(),
            ],
        ]);
    }

    /**
     * Add evidence to a filing that is still the member's to change.
     */
    public function addDocument(Request $request, AwardApplication $application): JsonResponse
    {
        $validated = $request->validate([
            'file' => ['required_without:url', 'nullable', 'file', 'max:'.max(1, (int) config('atutu.awards.applications.evidence_max_kb', 8192))],
            'url' => ['required_without:file', 'nullable', 'url', 'max:500'],
            'field' => ['nullable', 'string', 'max:60'],
            'caption' => ['nullable', 'string', 'max:300'],
        ]);

        $document = isset($validated['url']) && filled($validated['url'])
            ? $this->applications->addLink($application, $request->user(), (string) $validated['url'], $validated['field'] ?? null, $validated['caption'] ?? null)
            : $this->applications->addDocument($application, $request->user(), $request->file('file'), $validated['field'] ?? null, $validated['caption'] ?? null);

        return response()->json([
            'data' => [
                'id' => (int) $document->id,
                'field' => $document->field,
                'kind' => $document->kind,
                'name' => $document->original_name,
                'url' => $document->kind === AwardApplicationDocument::KIND_LINK ? $document->url : route('awards.applications.evidence', $document),
            ],
        ], 201);
    }

    public function removeDocument(Request $request, AwardApplication $application, AwardApplicationDocument $document): JsonResponse
    {
        $this->applications->removeDocument($application, $request->user(), $document);

        return response()->json(['data' => ['removed' => (int) $document->id]]);
    }

    /**
     * Answer a request for changes. This is a new revision, not an edit: the first filing
     * stays readable so a member can see what was asked and what they gave in return.
     */
    public function update(Request $request, AwardApplication $application): JsonResponse
    {
        $validated = $this->validateFiling($request, partial: true);

        $revised = $this->applications->resubmit(
            $application,
            $request->user(),
            $this->filingData($validated, $request),
            $this->evidenceFiles($request),
        );

        return response()->json(['data' => $this->summarise($revised, $request->user())]);
    }

    public function withdraw(Request $request, AwardApplication $application): JsonResponse
    {
        $validated = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        $withdrawn = $this->applications->withdraw($application, $request->user(), $validated['note'] ?? null);

        return response()->json(['data' => $this->summarise($withdrawn, $request->user())]);
    }

    /**
     * Second somebody else's entry. One row per member per entry, so a retried click is
     * answered with the same count rather than a bigger one.
     */
    public function support(Request $request, AwardApplication $application): JsonResponse
    {
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        $support = $this->applications->support($application, $request->user(), $validated['reason'] ?? null);

        return response()->json([
            'data' => ['id' => (int) $support->id, 'supports_count' => (int) $application->refresh()->supports_count],
            'meta' => ['created' => $support->wasRecentlyCreated],
        ], 201);
    }

    public function unsupport(Request $request, AwardApplication $application): JsonResponse
    {
        $this->applications->unsupport($application, $request->user());

        return response()->json(['data' => ['supports_count' => (int) $application->refresh()->supports_count]]);
    }

    /**
     * Evidence is served through this route and not from a public path.
     *
     * A tax statement and a link to a private stream are attached to an entry to prove a
     * claim to a reviewer; publishing them at a URL that survives a screenshot is a
     * different promise. The member who owns the filing and the people reviewing it are
     * the only readers, and the disk is private so there is no alternative URL to leak.
     */
    public function evidence(Request $request, AwardApplicationDocument $document): BinaryFileResponse|JsonResponse
    {
        $application = $document->application;

        // Deliberately not `canView`: seconding an entry makes you a reader of its progress,
        // not of the paperwork behind it. Backing a rival's filing should not hand anybody a
        // way to download somebody else's licence or ID.
        if ($application === null || ! $this->canReadEvidence($request->user(), $application)) {
            abort(404);
        }

        if ($document->isBlocked()) {
            // The file was held back by the scanner, so there is nothing to show and the
            // reason is the answer. Saying "no longer available" would send the member to
            // re-upload the very attachment the virus check is still holding.
            return response()->json([
                'message' => 'This attachment is quarantined while it is checked. A reviewer has been told.',
            ], 423);
        }

        $path = $this->media->reviewPath($document);

        // A link-type row has no bytes behind it; pointing the client at the source is the
        // honest answer and beats serving an empty file.
        if ($path === null) {
            return filled($document->url)
                ? response()->json(['data' => ['url' => $document->url]])
                : response()->json(['message' => 'This evidence is no longer available.'], 404);
        }

        // Only a picture or a PDF is safe to render in the browser tab; anything else
        // in the allowlist (an office file, a zip) downloads instead. The filename is
        // quoted through HeaderUtils so a crafted name cannot break the header.
        $mime = (string) ($document->mime ?: 'application/octet-stream');
        $inline = str_starts_with($mime, 'image/') || $mime === 'application/pdf';

        return response()->file($path, [
            'Content-Type' => $mime,
            'Content-Disposition' => HeaderUtils::makeDisposition(
                $inline ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT,
                (string) ($document->original_name ?: 'evidence'),
            ),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * What a member has been given: certificates, badges and points, including the ones
     * still waiting on a processing run so a stuck award is visible instead of absent.
     */
    public function recognitions(Request $request): JsonResponse
    {
        $user = $request->user();

        $rows = AwardRecognition::query()
            ->with(['category:id,name', 'edition:id,title,year'])
            ->where('user_id', $user->id)
            ->latest('id')
            ->limit(100)
            ->get();

        return response()->json([
            'data' => $rows->map(fn (AwardRecognition $recognition): array => [
                'id' => (int) $recognition->id,
                'kind' => $recognition->kind,
                'title' => $recognition->title,
                'issuer' => $recognition->issuer_name,
                'reference' => $recognition->reference_number,
                'verification_code' => $recognition->verification_code,
                'amount' => (int) $recognition->amount,
                'status' => $recognition->status,
                'category' => $recognition->category?->name,
                'edition' => $recognition->edition?->title,
                'issued_at' => $recognition->issued_at?->toIso8601String(),
                'revoked_at' => $recognition->revoked_at?->toIso8601String(),
            ])->all(),
        ]);
    }

    /**
     * The public half of a certificate: anybody holding one can check it.
     *
     * A revoked certificate answers `valid: false` with its detail rather than a 404, so
     * somebody reading a screenshot learns the truth instead of concluding the code was
     * never issued. Nothing else about the winner is exposed — a verifier is not a member.
     */
    public function verify(string $code): JsonResponse
    {
        $result = $this->processing->verify($code);

        return response()->json([
            'data' => [
                'valid' => $result['valid'],
                'title' => $result['recognition']?->title,
                'recipient_name' => $result['recognition']?->recipient_name,
                'issuer' => $result['recognition']?->issuer_name,
                'reference' => $result['recognition']?->reference_number,
                'category' => $result['recognition']?->category?->name,
                'edition' => $result['recognition']?->edition?->title,
                'issued_at' => $result['recognition']?->issued_at?->toIso8601String(),
                'status' => $result['valid'] ? 'valid' : 'not_valid',
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function summarise(AwardApplication $application, ?User $user): array
    {
        return [
            'id' => (int) $application->id,
            'reference' => $application->reference,
            'status' => $application->status,
            'entry_type' => $application->entry_type,
            'vertical' => $application->vertical,
            'revision' => (int) $application->revision,
            'name' => $application->name,
            'name_myanmar' => $application->name_myanmar,
            'work_title' => $application->work_title,
            'work_url' => $application->work_url,
            'eligibility_status' => $application->eligibility_status,
            'processing_status' => $application->processing_status,
            'result_status' => $application->result_status,
            'decision_code' => $application->decision_code,
            'decision_label' => filled($application->decision_code) ? ApplicationReasons::label((string) $application->decision_code) : null,
            'decision_note' => $application->decision_note,
            'category_id' => (int) $application->award_category_id,
            'category' => $application->category?->name,
            'edition_id' => (int) $application->award_edition_id,
            'edition' => $application->edition?->title,
            'is_mine' => (int) $application->applicant_user_id === (int) $user?->id,
            'is_subject' => (int) $application->subject_user_id === (int) $user?->id,
            'awaiting_days' => $application->awaitingDays(),
            'is_overdue' => $application->isOverdue(),
            'created_at' => $application->created_at?->toIso8601String(),
            'updated_at' => $application->updated_at?->toIso8601String(),
            'reviewed_at' => $application->reviewed_at?->toIso8601String(),
        ];
    }

    /**
     * What this member may do to this filing right now, so the client renders buttons
     * instead of guessing which of its calls would be refused.
     *
     * @return list<string>
     */
    private function actionsFor(AwardApplication $application, User $user): array
    {
        $actions = [];

        if ($application->isOpen() && $application->status !== AwardApplication::STATUS_APPROVED) {
            $actions[] = 'withdraw';
        }

        if ($application->status === AwardApplication::STATUS_CHANGES_REQUESTED
            && ! $application->correctionsLapsed()) {
            $actions[] = 'resubmit';
        }

        if ($application->status === AwardApplication::STATUS_SUBMITTED
            || $application->status === AwardApplication::STATUS_UNDER_REVIEW) {
            $actions[] = 'add_evidence';
        }

        if ($application->status === AwardApplication::STATUS_REJECTED) {
            $actions[] = 'file_new_entry';
        }

        if ($application->entry_type === AwardApplication::ENTRY_NOMINEE) {
            $actions[] = $application->supports->contains('user_id', $user->id)
                ? 'unsupport'
                : 'support';
        }

        return $actions;
    }

    /**
     * @return array<string, mixed>
     */
    private function validateFiling(Request $request, bool $partial = false): array
    {
        $rules = [
            'award_category_id' => [$partial ? 'sometimes' : 'required', 'integer', Rule::exists('award_categories', 'id')],
            'entry_type' => ['nullable', Rule::in(AwardApplication::ENTRY_TYPES)],
            'subject_user_id' => ['nullable', 'integer', 'min:1'],
            'vendor_id' => ['nullable', 'integer', 'min:1'],
            'name' => [$partial ? 'sometimes' : 'nullable', 'string', 'max:160'],
            'name_myanmar' => ['nullable', 'string', 'max:160'],
            'work_title' => ['nullable', 'string', 'max:200'],
            'work_url' => ['nullable', 'url', 'max:500'],
            'representative_name' => ['nullable', 'string', 'max:160'],
            'city' => ['nullable', 'string', 'max:120'],
            'bio' => ['nullable', 'string', 'max:4000'],
            'payload' => ['nullable', 'array'],
            'consent' => ['nullable', 'boolean'],
        ];

        $validated = $request->validate($rules);

        if ($partial || ! isset($validated['award_category_id'])) {
            return $validated;
        }

        $category = AwardCategory::query()->find((int) $validated['award_category_id']);

        if ($category === null) {
            return $validated;
        }

        // The category's own schema is the validation rule for the free-form half of the
        // filing, so a form that declares a required date rejects a submission without one
        // before the service ever sees it — and the message names the field the member
        // skipped. `validationRules()` already returns its keys as `payload.<field>`, which
        // is the shape the request is nested under; prefixing them a second time here would
        // ask for `payload.payload.release_date` and fail a filing that supplied the field.
        $rules = ApplicationFields::validationRules($category->fieldSchema());

        if ($rules !== []) {
            $request->validate($rules);
        }

        return $validated;
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function filingData(array $validated, Request $request): array
    {
        $data = $validated;
        $data['entry_type'] = (string) ($validated['entry_type'] ?? AwardApplication::ENTRY_SELF);
        $data['payload'] = (array) $request->input('payload', []);

        return $data;
    }

    /**
     * Evidence, grouped by the slot it belongs to.
     *
     * Everything is filed under `evidence` rather than the payload bag, where a schema field
     * named `file` would swallow it. A browser posting `evidence[proof_of_release]` — and a
     * test posting the same nested array — arrives as one `evidence` key holding a map of
     * slots, not as one key per slot; reading only a flat name would accept nothing from a
     * real form and refuse every entry for a missing attachment. Both shapes are walked, and
     * a slot may carry several files.
     *
     * @return array<string, list<UploadedFile>>
     */
    private function evidenceFiles(Request $request): array
    {
        $slots = [];

        foreach ($request->allFiles() as $key => $value) {
            $name = (string) $key;

            if (! str_starts_with($name, 'evidence')) {
                continue;
            }

            $suffix = trim(substr($name, strlen('evidence')), '.[]');

            if ($suffix === '') {
                // `evidence[slot]` — the slot is the array key it arrived under.
                foreach ((array) $value as $slot => $upload) {
                    $this->addToSlot($slots, is_int($slot) ? null : (string) $slot, $upload);
                }

                continue;
            }

            $this->addToSlot($slots, $suffix, $value);
        }

        return $slots;
    }

    /**
     * @param  array<string, list<UploadedFile>>  $slots
     */
    private function addToSlot(array &$slots, ?string $slot, mixed $value): void
    {
        // A file dropped in without naming its slot still counts as evidence; `general` is
        // where a reviewer will find it, rather than nowhere.
        $target = ApplicationFields::keyify((string) $slot);
        $target = $target === '' ? 'general' : $target;

        foreach ($value instanceof UploadedFile ? [$value] : (array) $value as $file) {
            if ($file instanceof UploadedFile) {
                $slots[$target][] = $file;
            }
        }
    }

    private function isOwner(User $user, AwardApplication $application): bool
    {
        return (int) $application->applicant_user_id === (int) $user->id
            || (int) $application->subject_user_id === (int) $user->id;
    }

    /**
     * Read access to the filing itself: its stage, its counts and its timeline.
     *
     * A member who seconded an entry is in on it — the crowd flow is "I backed this name,
     * let me see where it got to" — so they get the redacted `show()` view: the count and
     * the stage, never the filer's paperwork.
     */
    private function canView(User $user, AwardApplication $application): bool
    {
        return $this->isOwner($user, $application)
            || (bool) $user->is_admin
            || $application->supports()->where('user_id', $user->id)->exists();
    }

    /**
     * Read access to the evidence behind a filing, which is narrower on purpose. Backing a
     * rival's entry should not be a way to download somebody else's licence or ID.
     */
    private function canReadEvidence(User $user, AwardApplication $application): bool
    {
        return $this->isOwner($user, $application) || (bool) $user->is_admin;
    }

    /**
     * A filing nobody has any relationship with is a 404 rather than a 403, because "this
     * entry exists but you cannot see it" is itself an answer about another member's entry.
     */
    private function authorizeView(User $user, AwardApplication $application): void
    {
        if (! $this->canView($user, $application)) {
            abort(404);
        }
    }
}
