<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Awards\Models\AwardApplication;
use App\Modules\Awards\Models\AwardApplicationDocument;
use App\Modules\Awards\Models\AwardCategory;
use App\Modules\Awards\Models\AwardEdition;
use App\Modules\Awards\Models\AwardEligibilityRule;
use App\Modules\Awards\Services\ApplicationProcessingService;
use App\Modules\Awards\Services\AwardApplicationService;
use App\Modules\Awards\Services\EligibilityService;
use App\Modules\Awards\Support\ApplicationFields;
use App\Modules\Awards\Support\ApplicationReasons;
use App\Modules\Awards\Support\ApplicationWorkflow;
use App\Modules\Awards\Support\AwardApplicationMedia;
use App\Modules\Awards\Support\AwardVerticals;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * The desk where an awards entry is decided.
 *
 * The ceremony console runs the ballot; this one runs the paperwork before it. Every move a
 * reviewer can make is a call into AwardApplicationService or ApplicationProcessingService,
 * never an `update()` on the row: eligibility is re-evaluated at the moment of approval,
 * transitions are refused by the workflow map, and each decision writes its event, audit line
 * and notification inside the service that owns them. A console that wrote statuses itself
 * would be a second set of rules — the thing an appeal is always about.
 *
 * It deliberately does not sit behind the awards on/off switch. Toggling the public surface
 * stops new filings; it does not answer for the ones already in the queue, which still have
 * members waiting on a decision.
 */
class AdminAwardApplicationsController extends Controller
{
    use InteractsWithAdminPanel;

    /** Rule keys whose verdict is a number comparison. */
    private const NUMERIC_KEYS = ['account_age_days', 'field_min', 'field_max'];

    /** Rule keys that bound the eligible release window. */
    private const DATE_KEYS = ['work_period_start', 'work_period_end'];

    /** Rule keys that read a list of accepted values. */
    private const OPTION_KEYS = ['account_type', 'subject_account_type', 'city', 'field_one_of'];

    /** Rule keys that point at one field of the category's own entry form. */
    private const FIELD_KEYS = ['field_required', 'field_min', 'field_max', 'field_one_of'];

    public function __construct(
        private readonly AwardApplicationService $applications,
        private readonly ApplicationProcessingService $processing,
        private readonly EligibilityService $eligibility,
        private readonly AwardVerticals $verticals,
        private readonly AwardApplicationMedia $media,
    ) {}

    /**
     * Every write is recorded with the operator as well as the service's own audit line.
     *
     * The two are not duplicates: the service logs the decision, this logs that *this desk*
     * made it, which is what an operator is asked about afterwards.
     */
    private function audit(Request $request, string $action, ?Model $subject = null, array $meta = []): void
    {
        app(AuditLogger::class)->log($action, $request->user(), $subject, $meta);
    }

    public function index(Request $request): View
    {
        $this->authorizeAdmin($request);

        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'awaiting');
        $vertical = (string) $request->query('vertical', 'all');
        $editionId = (int) $request->query('edition', 0);
        $categoryId = (int) $request->query('category', 0);
        $overdue = $request->query('sla') === 'overdue';

        [$sortKey, $sortColumn, $sortDirection] = $this->resolveSort($request, [
            'submitted' => 'created_at',
            'updated' => 'updated_at',
            'reference' => 'reference',
        ], 'submitted');

        $query = AwardApplication::query()
            ->with(['category:id,name,slug', 'edition:id,title,year', 'applicant', 'reviewer:id,name'])
            ->withCount(['documents', 'supports'])
            ->when($status === 'awaiting', fn (Builder $q) => $q->awaitingReview())
            ->when($status !== 'awaiting' && in_array($status, AwardApplication::STATUSES, true),
                fn (Builder $q) => $q->where('status', $status))
            ->when($vertical !== 'all' && $vertical !== '', fn (Builder $q) => $q->where('vertical', $vertical))
            ->when($editionId > 0, fn (Builder $q) => $q->where('award_edition_id', $editionId))
            ->when($categoryId > 0, fn (Builder $q) => $q->where('award_category_id', $categoryId))
            ->when($search !== '', function (Builder $q) use ($search): void {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%';
                $q->where(function (Builder $inner) use ($like): void {
                    $inner->where('reference', 'like', $like)
                        ->orWhere('name', 'like', $like)
                        ->orWhere('work_title', 'like', $like);
                });
            })
            ->orderBy($sortColumn, $sortDirection);

        // The SLA is a per-category number resolved in PHP, so it cannot ride on the SQL
        // sort. It filters the page it is given rather than pretending to be a column.
        $applications = $query->paginate(50)->withQueryString();

        if ($overdue) {
            $applications->setCollection(
                $applications->getCollection()->filter(fn (AwardApplication $a): bool => $a->isOverdue())->values()
            );
        }

        return view('admin.awards.applications', [
            'applications' => $applications,
            'search' => $search,
            'status' => $status,
            'vertical' => $vertical,
            'editionId' => $editionId,
            'categoryId' => $categoryId,
            'overdue' => $overdue,
            'sort' => $sortKey,
            'direction' => $sortDirection,
            'statuses' => AwardApplication::STATUSES,
            'verticals' => $this->verticals->labels(),
            'editions' => AwardEdition::query()->orderByDesc('year')->orderBy('title')->get(['id', 'title', 'year']),
            'categories' => AwardCategory::query()->orderBy('name')->get(['id', 'name', 'award_edition_id']),
            'stats' => $this->stats(),
            'currency' => (string) config('atutu.wallet.currency', 'MMK'),
        ]);
    }

    /**
     * @return array{awaiting: int, overdue: int, corrections: int, unprocessed: int, decided_today: int}
     */
    private function stats(): array
    {
        $decidedToday = AwardApplication::query()
            ->whereIn('status', [AwardApplication::STATUS_APPROVED, AwardApplication::STATUS_REJECTED])
            ->whereDate('reviewed_at', today())
            ->count();

        return [
            'awaiting' => AwardApplication::query()->awaitingReview()->count(),
            'corrections' => AwardApplication::query()
                ->where('status', AwardApplication::STATUS_CHANGES_REQUESTED)->count(),
            'unprocessed' => AwardApplication::query()->readyToProcess()->count(),
            'decided_today' => $decidedToday,
            // Same per-row reason as the filter above: the bar comes from the entry's own
            // category, so the count walks the queue instead of running one comparison.
            'overdue' => AwardApplication::query()->awaitingReview()->cursor()
                ->filter(fn (AwardApplication $a): bool => $a->isOverdue())->count(),
        ];
    }

    public function show(Request $request, AwardApplication $application): View
    {
        $this->authorizeAdmin($request);

        $application->load([
            'category', 'edition', 'applicant', 'subject', 'reviewer', 'parent',
            'documents.uploader', 'events.actor', 'supports.user', 'nominee', 'recognitions', 'revisions',
        ]);

        $verdict = $application->eligibility_snapshot ?: null;

        return view('admin.awards.application', [
            'application' => $application,
            'reasons' => ApplicationReasons::all(),
            'correctable' => ApplicationReasons::CORRECTABLE,
            'actions' => $this->actionsFor($request->user(), $application),
            'rules' => $application->category !== null ? $this->eligibility->rulesFor($application->category) : [],
            'snapshot' => $verdict,
            'documentsPending' => $application->documents
                ->where('review_state', AwardApplicationDocument::REVIEW_AWAITING)->count(),
        ]);
    }

    /**
     * Which buttons this reviewer may press, worked out from the workflow map rather than
     * from a status the view guesses at.
     *
     * @return array{claim: bool, decide: bool, corrections: bool, reopen: bool, process: bool, note: bool}
     */
    private function actionsFor(?Model $actor, AwardApplication $application): array
    {
        $user = $actor instanceof User ? $actor : null;
        $mayReview = ApplicationWorkflow::mayReview($user, (int) $application->applicant_user_id, $application->subject_user_id);

        return [
            'claim' => $mayReview && $application->status === AwardApplication::STATUS_SUBMITTED,
            'decide' => $mayReview && $application->isAwaitingReview(),
            'corrections' => $mayReview && $application->isAwaitingReview(),
            'reopen' => $mayReview && $application->status === AwardApplication::STATUS_REJECTED,
            'process' => $application->status === AwardApplication::STATUS_APPROVED
                && $application->processing_status !== AwardApplication::PROCESSING_COMPLETE,
            'note' => $mayReview,
        ];
    }

    /**
     * Evidence, streamed to the reviewer who is deciding on it.
     *
     * The document has to belong to the entry it is opened from: two ids in one URL is a
     * convenience that would otherwise let a reviewer (or a shared admin session) reach an
     * attachment by pairing an entry they can see with a document number they guessed.
     */
    public function document(Request $request, AwardApplication $application, AwardApplicationDocument $document): BinaryFileResponse|RedirectResponse|View
    {
        $this->authorizeAdmin($request);

        if ((int) $document->award_application_id !== (int) $application->id) {
            abort(404);
        }

        if ($document->isBlocked()) {
            return view('admin.awards.quarantined', ['document' => $document, 'application' => $application]);
        }

        if ($document->kind === AwardApplicationDocument::KIND_LINK && ! $this->media->exists($document->path)) {
            return redirect()->away($document->url);
        }

        $path = $this->media->reviewPath($document);

        if ($path === null) {
            return back()->with('error', 'That attachment is no longer on disk.');
        }

        // Same rule as the member route: only a picture or a PDF renders in the tab.
        // Anything else in the allowlist downloads, and the name is quoted so a
        // crafted original cannot break the header.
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

    public function claim(Request $request, AwardApplication $application): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $this->applications->claimForReview($application, $request->user());
        $this->audit($request, 'admin.awards.applications.claimed', $application, ['reference' => $application->reference]);

        return redirect()->route('admin.awards.applications.show', $application)
            ->with('status', 'Entry marked as yours to review.');
    }

    public function approve(Request $request, AwardApplication $application): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $request->validate(['note' => ['nullable', 'string', 'max:2000']]);

        // Approval re-runs eligibility inside the service; processing is a separate call so a
        // decision and its consequences can never be recorded as one unlabeled click.
        $this->applications->approve($application, $request->user(), $request->input('note'));
        $this->audit($request, 'admin.awards.applications.approved', $application, [
            'reference' => $application->reference,
            'auto_process' => (bool) $request->boolean('process_now'),
        ]);

        $note = 'Approved. The member has been told.';

        if ($request->boolean('process_now')) {
            $result = $this->processing->process($application->refresh(), $request->user());
            $note .= $result['created'] ? ' It is on the ballot.' : ' It was already on the ballot.';
        } else {
            $note .= ' Run processing to place it on the ballot.';
        }

        return redirect()->route('admin.awards.applications.show', $application)->with('status', $note);
    }

    public function reject(Request $request, AwardApplication $application): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $data = $request->validate([
            'decision_code' => ['required', 'string', Rule::in(ApplicationReasons::CODES)],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $this->applications->reject($application, $request->user(), (string) $data['decision_code'], $data['note'] ?? null);
        $this->audit($request, 'admin.awards.applications.rejected', $application, [
            'reference' => $application->reference,
            'code' => $data['decision_code'],
        ]);

        return redirect()->route('admin.awards.applications.show', $application)
            ->with('status', 'Rejected and the reason went to the member.');
    }

    public function changes(Request $request, AwardApplication $application): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $data = $request->validate([
            'decision_code' => ['required', 'string', Rule::in(ApplicationReasons::CORRECTABLE)],
            'note' => ['required', 'string', 'max:2000'],
        ]);

        $this->applications->requestChanges($application, $request->user(), (string) $data['decision_code'], $data['note']);
        $this->audit($request, 'admin.awards.applications.changes_requested', $application, [
            'reference' => $application->reference,
            'code' => $data['decision_code'],
        ]);

        return redirect()->route('admin.awards.applications.show', $application)
            ->with('status', 'Sent back for corrections with a deadline the member can see.');
    }

    public function reopen(Request $request, AwardApplication $application): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $request->validate(['note' => ['required', 'string', 'max:2000']]);

        $this->applications->reopen($application, $request->user(), $request->input('note'));
        $this->audit($request, 'admin.awards.applications.reopened', $application, ['reference' => $application->reference]);

        return redirect()->route('admin.awards.applications.show', $application)
            ->with('status', 'Reopened. It is back under review, not approved.');
    }

    public function note(Request $request, AwardApplication $application): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $data = $request->validate(['message' => ['required', 'string', 'max:2000']]);

        $this->applications->note($application, $request->user(), (string) $data['message']);

        return redirect()->route('admin.awards.applications.show', $application)
            ->with('status', 'Internal note added. The member does not see it.');
    }

    public function reviewDocument(Request $request, AwardApplication $application, AwardApplicationDocument $document): RedirectResponse
    {
        $this->authorizeAdmin($request);

        if ((int) $document->award_application_id !== (int) $application->id) {
            abort(404);
        }

        $data = $request->validate([
            'review_state' => ['required', Rule::in([
                AwardApplicationDocument::REVIEW_ACCEPTED,
                AwardApplicationDocument::REVIEW_REJECTED,
            ])],
            'review_note' => ['nullable', 'string', 'max:300'],
        ]);

        $this->applications->reviewDocument($document, $request->user(), (string) $data['review_state'], $data['review_note'] ?? null);
        $this->audit($request, 'admin.awards.documents.reviewed', $document, [
            'application' => $application->reference,
            'state' => $data['review_state'],
        ]);

        return redirect()->route('admin.awards.applications.show', $application)
            ->with('status', 'Attachment marked '.$data['review_state'].'.');
    }

    /**
     * Carry an approved decision out, or sweep the whole backlog.
     *
     * Separate from approve() on purpose: a decision that cannot be turned into a ballot line
     * (the category vanished, the nominee cap moved) should leave the approval intact and
     * report the failure, not quietly reverse a judgement somebody already made.
     */
    public function process(Request $request, AwardApplication $application): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $result = $this->processing->process($application, $request->user());
        $this->audit($request, 'admin.awards.applications.processed', $application, [
            'reference' => $application->reference,
            'created' => $result['created'],
        ]);

        return redirect()->route('admin.awards.applications.show', $application)
            ->with('status', $result['created']
                ? 'Processed. The entry is on the ballot.'
                : 'Already on the ballot — nothing was added a second time.');
    }

    public function sweep(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $edition = $request->input('edition') ? AwardEdition::query()->find((int) $request->input('edition')) : null;

        $counts = $this->processing->processQueue($edition);
        $this->audit($request, 'admin.awards.applications.swept', $edition, $counts);

        return redirect()->route('admin.awards.applications.index')
            ->with('status', sprintf(
                'Processing run: %d placed on the ballot, %d already there or withdrawn, %d failed.',
                $counts['processed'],
                $counts['skipped'],
                $counts['failed'],
            ));
    }

    /**
     * The published eligibility rules, and what each one would do right now.
     *
     * Listed by scope so an operator can see the layering a category inherits before they
     * add a fourth floor to it.
     */
    public function rules(Request $request): View
    {
        $this->authorizeAdmin($request);

        $scope = (string) $request->query('scope', 'all');

        $rules = AwardEligibilityRule::query()
            ->with(['category:id,name', 'edition:id,title,year'])
            ->when(in_array($scope, AwardEligibilityRule::SCOPES, true), fn (Builder $q) => $q->where('scope', $scope))
            // Narrowest scope first, because that is the layer an operator is most likely
            // hunting for when a category behaves differently from the rest of the platform.
            ->orderByRaw("CASE scope WHEN 'category' THEN 0 WHEN 'edition' THEN 1 WHEN 'vertical' THEN 2 ELSE 3 END")
            ->orderBy('position')
            ->orderBy('id')
            ->limit(300)
            ->get();

        return view('admin.awards.eligibility', [
            'rules' => $rules,
            'scope' => $scope,
            'keys' => EligibilityService::KEYS,
            'comparators' => AwardEligibilityRule::COMPARATORS,
            'scopes' => AwardEligibilityRule::SCOPES,
            'verticals' => $this->verticals->labels(),
            'editions' => AwardEdition::query()->orderByDesc('year')->get(['id', 'title', 'year']),
            'categories' => AwardCategory::query()->orderBy('name')->get(['id', 'name', 'award_edition_id']),
            'floor' => (int) config('atutu.awards.min_account_age_days', 0),
        ]);
    }

    public function storeRule(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $data = $this->validateRule($request);

        $rule = AwardEligibilityRule::query()->create($data + [
            'created_by' => $request->user()->id,
            'active' => $request->boolean('active', true),
        ]);

        $this->audit($request, 'admin.awards.eligibility.created', $rule, [
            'scope' => $rule->scope,
            'rule_key' => $rule->rule_key,
            'comparator' => $rule->comparator,
        ]);

        return redirect()->route('admin.awards.eligibility.index')
            ->with('status', 'Rule published. It applies to the next filing, not to a decision already made.');
    }

    public function updateRule(Request $request, AwardEligibilityRule $rule): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $data = $this->validateRule($request);

        $rule->fill($data);
        $rule->active = $request->boolean('active', (bool) $rule->active);
        $rule->save();

        $this->audit($request, 'admin.awards.eligibility.updated', $rule, [
            'scope' => $rule->scope,
            'rule_key' => $rule->rule_key,
            'value' => $rule->value,
        ]);

        return redirect()->route('admin.awards.eligibility.index')
            ->with('status', 'Rule updated. Entries already approved keep the snapshot they were judged against.');
    }

    public function destroyRule(Request $request, AwardEligibilityRule $rule): RedirectResponse
    {
        $this->authorizeAdmin($request);

        // Deactivating rather than deleting: a removed row cannot explain a season later why
        // somebody was turned away, and the snapshot on each entry points at a key, not an id.
        $rule->forceFill(['active' => false])->save();

        $this->audit($request, 'admin.awards.eligibility.retired', $rule, [
            'scope' => $rule->scope,
            'rule_key' => $rule->rule_key,
        ]);

        return redirect()->route('admin.awards.eligibility.index')
            ->with('status', 'Rule retired. Past decisions still show what was applied.');
    }

    /**
     * The rule form, turned into a row.
     *
     * `value` is a small bag the engine reads by key — amount, date, options, field — so the
     * form asks for those four things instead of a JSON box an operator has to get
     * syntactically right. Every key needs the one it reads, and a rule stored without it is
     * worse than no rule: the engine treats an empty comparison list as "everybody passes",
     * so the operator gets a published bar that has never once stopped anybody.
     *
     * @return array<string, mixed>
     */
    private function validateRule(Request $request): array
    {
        $data = $request->validate([
            'scope' => ['required', Rule::in(AwardEligibilityRule::SCOPES)],
            'vertical' => ['nullable', 'string', 'max:'.AwardVerticals::MAX],
            'award_edition_id' => ['nullable', 'integer', 'exists:award_editions,id'],
            'award_category_id' => ['nullable', 'integer', 'exists:award_categories,id'],
            'rule_key' => ['required', Rule::in(EligibilityService::KEYS)],
            'comparator' => ['required', Rule::in(AwardEligibilityRule::COMPARATORS)],
            'value_amount' => ['nullable', 'numeric'],
            'value_date' => ['nullable', 'date'],
            'value_options' => ['nullable', 'string', 'max:1000'],
            'value_field' => ['nullable', 'string', 'max:80'],
            'message' => ['nullable', 'string', 'max:500'],
            'blocking' => ['boolean'],
            'position' => ['nullable', 'integer', 'min:0', 'max:999'],
        ]);

        $scope = (string) $data['scope'];
        $key = (string) $data['rule_key'];
        $errors = [];

        // A rule scoped to a category with no category on it reads as a global one to the
        // engine, which is the opposite of what an override is for.
        [$targetField, $targetMessage] = match ($scope) {
            AwardEligibilityRule::SCOPE_VERTICAL => ['vertical', 'Choose which mini-app this rule applies to.'],
            AwardEligibilityRule::SCOPE_EDITION => ['award_edition_id', 'Choose the ceremony this rule applies to.'],
            AwardEligibilityRule::SCOPE_CATEGORY => ['award_category_id', 'Choose the award this rule applies to.'],
            default => [null, null],
        };

        if ($targetField !== null && blank($data[$targetField] ?? null)) {
            $errors[$targetField] = [$targetMessage];
        }

        $category = $scope === AwardEligibilityRule::SCOPE_CATEGORY && filled($data['award_category_id'] ?? null)
            ? AwardCategory::query()->find((int) $data['award_category_id'])
            : null;

        if ($scope === AwardEligibilityRule::SCOPE_CATEGORY && $category === null && ! isset($errors['award_category_id'])) {
            $errors['award_category_id'] = ['That award no longer exists. Choose another.'];
        }

        $value = [];

        if (in_array($key, self::FIELD_KEYS, true)) {
            if (blank($data['value_field'] ?? null)) {
                $errors['value_field'] = ['Name the field on the entry form this rule checks.'];
            } else {
                $value['field'] = ApplicationFields::keyify((string) $data['value_field']);
            }
        }

        if (in_array($key, self::NUMERIC_KEYS, true)) {
            if (blank($data['value_amount'] ?? null)) {
                $errors['value_amount'] = ['This rule needs a number to compare against.'];
            } else {
                $value['amount'] = (float) $data['value_amount'];
            }
        }

        if (in_array($key, self::DATE_KEYS, true)) {
            if (blank($data['value_date'] ?? null)) {
                $errors['value_date'] = ['This rule needs a date to compare against.'];
            } else {
                $value['date'] = (string) $data['value_date'];
            }
        }

        if (in_array($key, self::OPTION_KEYS, true)) {
            $options = collect(explode(',', (string) ($data['value_options'] ?? '')))
                ->map(fn (mixed $option): string => mb_strtolower(trim((string) $option)))
                ->filter(fn (string $option): bool => $option !== '')
                ->unique()
                ->values()
                ->all();

            if ($options === []) {
                $errors['value_options'] = ['List at least one accepted value, comma separated.'];
            } else {
                $value['options'] = $options;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'scope' => $scope,
            'vertical' => $scope === AwardEligibilityRule::SCOPE_VERTICAL ? (string) $data['vertical'] : null,
            // A category rule still records its ceremony so the operator sees one lineage in
            // the list; resolution runs on the narrower id regardless.
            'award_edition_id' => match ($scope) {
                AwardEligibilityRule::SCOPE_EDITION => (int) $data['award_edition_id'],
                AwardEligibilityRule::SCOPE_CATEGORY => $category?->award_edition_id,
                default => null,
            },
            'award_category_id' => $scope === AwardEligibilityRule::SCOPE_CATEGORY ? (int) $data['award_category_id'] : null,
            'rule_key' => $key,
            'comparator' => (string) $data['comparator'],
            'value' => $value === [] ? null : $value,
            'message' => filled($data['message'] ?? null) ? (string) $data['message'] : null,
            'blocking' => $request->boolean('blocking', true),
            'position' => (int) ($data['position'] ?? 0),
        ];
    }
}
