<?php

namespace App\Modules\Trade\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeTender;
use App\Modules\Trade\Models\TradeTenderBid;
use App\Modules\Trade\Models\TradeTenderClarification;
use App\Modules\Trade\Models\TradeTenderLot;
use App\Modules\Trade\Support\TradeMoney;
use App\Modules\Users\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Publishes and drives G2B tenders. Bids are written by BidService; this
 * service only owns the tender lifecycle and the procurement guard rails.
 */
class TenderService
{
    /**
     * @var list<string>
     */
    private const EDITABLE_FIELDS = [
        'title',
        'description',
        'method',
        'category',
        'budget',
        'evaluation_method',
        'requires_bid_bond',
        'bid_bond_amount',
        'evaluation_criteria',
        'eligibility',
    ];

    public function __construct(
        private readonly TradeAccessService $access,
        private readonly TradeAuditService $audit,
        private readonly NotificationService $notifications,
    ) {}

    public function maxLots(): int
    {
        return max(1, (int) config('atutu.trades.tenders.max_lots', 50));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(User $actor, TradeOrganization $agency, array $attributes): TradeTender
    {
        $this->assertAgency($actor, $agency);

        $method = (string) ($attributes['method'] ?? TradeTender::METHOD_OPEN);

        if (! in_array($method, TradeTender::METHODS, true)) {
            throw ValidationException::withMessages([
                'method' => ['Choose a valid tender method.'],
            ]);
        }

        $evaluationMethod = (string) ($attributes['evaluation_method'] ?? TradeTender::EVALUATION_WEIGHTED);

        if (! in_array($evaluationMethod, TradeTender::EVALUATION_METHODS, true)) {
            throw ValidationException::withMessages([
                'evaluation_method' => ['Choose a valid evaluation method.'],
            ]);
        }

        $currency = TradeMoney::currency($attributes['currency'] ?? null);
        $deadline = $this->futureDate($attributes['submission_deadline_at'] ?? null, 'submission_deadline_at');
        $opening = $this->futureDate($attributes['opening_at'] ?? null, 'opening_at');

        if ($opening->lt($deadline)) {
            throw ValidationException::withMessages([
                'opening_at' => ['Bids must open on or after the submission deadline.'],
            ]);
        }

        $criteria = $this->criteria($attributes['evaluation_criteria'] ?? null, $evaluationMethod);
        $lots = $this->normalizeLots($attributes['lots'] ?? []);

        return DB::transaction(function () use ($actor, $agency, $attributes, $method, $evaluationMethod, $currency, $deadline, $opening, $criteria, $lots): TradeTender {
            $tender = TradeTender::query()->create([
                ...Arr::only($attributes, self::EDITABLE_FIELDS),
                'number' => $this->nextNumber(),
                'agency_org_id' => $agency->id,
                'created_by' => $actor->id,
                'method' => $method,
                'evaluation_method' => $evaluationMethod,
                'category' => $attributes['category'] ?? 'other',
                'budget' => max(0, (int) ($attributes['budget'] ?? 0)),
                'currency' => $currency,
                'currency_exponent' => TradeMoney::exponent($currency),
                'submission_deadline_at' => $deadline,
                'opening_at' => $opening,
                'evaluation_deadline_at' => isset($attributes['evaluation_deadline_at'])
                    ? Carbon::parse($attributes['evaluation_deadline_at'])
                    : null,
                'evaluation_criteria' => $criteria,
                'eligibility' => $attributes['eligibility'] ?? null,
                'requires_bid_bond' => (bool) ($attributes['requires_bid_bond'] ?? false),
                'bid_bond_amount' => isset($attributes['bid_bond_amount'])
                    ? max(0, (int) $attributes['bid_bond_amount'])
                    : null,
                'status' => TradeTender::STATUS_DRAFT,
            ]);

            $this->writeLots($tender, $lots);

            $this->audit->record($tender, 'tender.created', $actor, (int) $agency->id, null, $tender->status, null, [
                'lots' => count($lots),
                'budget' => (int) $tender->budget,
            ]);

            return $tender->refresh()->load(['lots', 'agency']);
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(User $actor, TradeTender $tender, array $attributes): TradeTender
    {
        $this->assertManager($actor, $tender);

        if ($tender->status !== TradeTender::STATUS_DRAFT) {
            throw ValidationException::withMessages([
                'tender' => ['Only a draft tender can be edited.'],
            ]);
        }

        if (array_key_exists('submission_deadline_at', $attributes) || array_key_exists('opening_at', $attributes)) {
            $deadline = array_key_exists('submission_deadline_at', $attributes)
                ? $this->futureDate($attributes['submission_deadline_at'], 'submission_deadline_at')
                : $tender->submission_deadline_at;
            $opening = array_key_exists('opening_at', $attributes)
                ? $this->futureDate($attributes['opening_at'], 'opening_at')
                : $tender->opening_at;

            if ($opening->lt($deadline)) {
                throw ValidationException::withMessages([
                    'opening_at' => ['Bids must open on or after the submission deadline.'],
                ]);
            }

            $attributes['submission_deadline_at'] = $deadline;
            $attributes['opening_at'] = $opening;
        }

        if (isset($attributes['currency'])) {
            $currency = TradeMoney::currency($attributes['currency']);
            $attributes['currency'] = $currency;
            $attributes['currency_exponent'] = TradeMoney::exponent($currency);
        }

        if (array_key_exists('evaluation_criteria', $attributes) || array_key_exists('evaluation_method', $attributes)) {
            $attributes['evaluation_criteria'] = $this->criteria(
                $attributes['evaluation_criteria'] ?? $tender->evaluation_criteria,
                (string) ($attributes['evaluation_method'] ?? $tender->evaluation_method),
            );
        }

        if (array_key_exists('method', $attributes) && ! in_array($attributes['method'], TradeTender::METHODS, true)) {
            throw ValidationException::withMessages([
                'method' => ['Choose a valid tender method.'],
            ]);
        }

        $tender->fill(Arr::only($attributes, [
            ...self::EDITABLE_FIELDS,
            'currency',
            'currency_exponent',
            'submission_deadline_at',
            'opening_at',
            'evaluation_deadline_at',
        ]));
        $tender->save();

        if (array_key_exists('lots', $attributes)) {
            $lots = $this->normalizeLots($attributes['lots']);
            DB::transaction(fn () => $this->writeLots($tender, $lots));
        }

        $this->audit->record($tender, 'tender.updated', $actor, (int) $tender->agency_org_id);

        return $tender->refresh()->load(['lots', 'agency']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function addLot(User $actor, TradeTender $tender, array $attributes): TradeTenderLot
    {
        $this->assertManager($actor, $tender);

        if ($tender->status !== TradeTender::STATUS_DRAFT) {
            throw ValidationException::withMessages([
                'tender' => ['Lots can only be added to a draft tender.'],
            ]);
        }

        if ($tender->lots()->count() >= $this->maxLots()) {
            throw ValidationException::withMessages([
                'lots' => ['A tender can contain at most '.$this->maxLots().' lots.'],
            ]);
        }

        $lotNo = (int) ($attributes['lot_no'] ?? ($tender->lots()->max('lot_no') + 1));

        if ($tender->lots()->where('lot_no', $lotNo)->exists()) {
            throw ValidationException::withMessages([
                'lot_no' => ['That lot number is already used on this tender.'],
            ]);
        }

        $lot = $this->normalizeLot($attributes, $lotNo);
        $lot = $tender->lots()->create($lot);

        $this->audit->record($tender, 'tender.lot_added', $actor, (int) $tender->agency_org_id, null, $tender->status, null, [
            'lot_id' => $lot->id,
            'lot_no' => $lot->lot_no,
        ]);

        return $lot;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateLot(User $actor, TradeTender $tender, TradeTenderLot $lot, array $attributes): TradeTenderLot
    {
        $this->assertManager($actor, $tender);

        if ($lot->tender_id !== $tender->id) {
            abort(404);
        }

        if ($tender->status !== TradeTender::STATUS_DRAFT) {
            throw ValidationException::withMessages([
                'tender' => ['Lots can only be edited while the tender is a draft.'],
            ]);
        }

        $normalized = $this->normalizeLot([
            ...$lot->only(['title', 'description', 'quantity', 'unit', 'budget', 'specs', 'delivery_at']),
            ...$attributes,
        ], (int) $lot->lot_no);

        $lot->fill($normalized)->save();

        $this->audit->record($tender, 'tender.lot_updated', $actor, (int) $tender->agency_org_id, null, $tender->status, null, [
            'lot_id' => $lot->id,
        ]);

        return $lot->refresh();
    }

    public function publish(User $actor, TradeTender $tender): TradeTender
    {
        $agency = $this->agency($tender);
        $member = $this->access->member($actor, $agency);

        abort_if(
            ! $this->access->canApprove($actor, $agency) && ! $this->access->isAdmin($actor),
            403,
            'Only an agency approver can publish a tender.',
        );

        if ($tender->status !== TradeTender::STATUS_DRAFT) {
            throw ValidationException::withMessages([
                'tender' => ['Only a draft tender can be published.'],
            ]);
        }

        if ((int) $tender->created_by === (int) $actor->id && ! $this->access->isAdmin($actor)) {
            throw ValidationException::withMessages([
                'approver' => ['The tender creator cannot also approve publication.'],
            ]);
        }

        if ($tender->lots()->count() === 0) {
            throw ValidationException::withMessages([
                'lots' => ['Add at least one lot before publishing.'],
            ]);
        }

        if ($tender->submission_deadline_at === null || $tender->submission_deadline_at->isPast()) {
            throw ValidationException::withMessages([
                'submission_deadline_at' => ['The submission deadline must be in the future.'],
            ]);
        }

        if (! $agency->canTrade()) {
            throw ValidationException::withMessages([
                'organization' => ['Verify the procuring agency before publishing tenders.'],
            ]);
        }

        $from = $tender->status;

        $tender->forceFill([
            'status' => TradeTender::STATUS_PUBLISHED,
            'published_at' => now(),
            'published_by' => $actor->id,
        ])->save();

        $this->audit->record($tender, 'tender.published', $actor, (int) $agency->id, $from, $tender->status, null, [
            'approver_role' => $member->role,
        ]);

        return $tender->refresh();
    }

    public function close(User $actor, TradeTender $tender): TradeTender
    {
        $this->assertManager($actor, $tender);

        if ($tender->status !== TradeTender::STATUS_PUBLISHED) {
            throw ValidationException::withMessages([
                'tender' => ['Only a published tender can be closed.'],
            ]);
        }

        $from = $tender->status;
        $tender->forceFill([
            'status' => TradeTender::STATUS_CLOSED,
            'closed_at' => now(),
        ])->save();

        $this->audit->record($tender, 'tender.closed', $actor, (int) $tender->agency_org_id, $from, $tender->status);

        return $tender->refresh();
    }

    public function open(User $actor, TradeTender $tender): TradeTender
    {
        $this->assertManager($actor, $tender);

        if (in_array($tender->status, [
            TradeTender::STATUS_EVALUATING,
            TradeTender::STATUS_AWARDED,
            TradeTender::STATUS_CANCELLED,
            TradeTender::STATUS_FAILED,
        ], true)) {
            throw ValidationException::withMessages([
                'tender' => ['Bids for this tender have already been opened.'],
            ]);
        }

        if ($tender->opening_at !== null && now()->lt($tender->opening_at)) {
            throw ValidationException::withMessages([
                'opening_at' => ['Bids cannot be opened before the scheduled opening time.'],
            ]);
        }

        $from = $tender->status;

        $tender = DB::transaction(function () use ($actor, $tender, $from): TradeTender {
            $tender->forceFill([
                'status' => TradeTender::STATUS_EVALUATING,
                'opened_at' => now(),
                'opened_by' => $actor->id,
                'closed_at' => $tender->closed_at ?? now(),
            ])->save();

            $tender->bids()
                ->where('status', TradeTenderBid::STATUS_SUBMITTED)
                ->whereNull('opened_at')
                ->update(['opened_at' => now(), 'updated_at' => now()]);

            $this->audit->record($tender, 'tender.opened', $actor, (int) $tender->agency_org_id, $from, $tender->status, null, [
                'bid_ids' => $tender->bids()->pluck('id')->map(fn ($id) => (int) $id)->all(),
            ]);

            return $tender;
        });

        $this->notifyBidders(
            $tender,
            'trade.tender_opened',
            'Tender bids opened',
            'Bids for '.$tender->title.' have been opened for evaluation.',
        );

        return $tender->refresh();
    }

    /**
     * Close published tenders whose submission window has elapsed. Bid
     * submission already rejects late bids; this keeps the visible status and
     * the audit chain aligned with the deadline.
     */
    public function closeDue(): int
    {
        $count = 0;

        TradeTender::query()
            ->where('status', TradeTender::STATUS_PUBLISHED)
            ->whereNotNull('submission_deadline_at')
            ->where('submission_deadline_at', '<=', now())
            ->chunkById(100, function ($tenders) use (&$count): void {
                foreach ($tenders as $tender) {
                    $from = $tender->status;

                    $tender->forceFill([
                        'status' => TradeTender::STATUS_CLOSED,
                        'closed_at' => $tender->closed_at ?? now(),
                    ])->save();

                    $this->audit->record(
                        $tender,
                        'tender.closed',
                        null,
                        (int) $tender->agency_org_id,
                        $from,
                        $tender->status,
                        'submission_deadline_passed',
                        ['automatic' => true],
                    );

                    $count++;
                }
            });

        return $count;
    }

    /**
     * Open bids for tenders whose scheduled opening time has arrived. Mirrors
     * {@see open()} but runs without an actor, so the audit event records the
     * system as the origin.
     */
    public function openDue(): int
    {
        $count = 0;

        TradeTender::query()
            ->whereIn('status', [TradeTender::STATUS_PUBLISHED, TradeTender::STATUS_CLOSED])
            ->whereNull('opened_at')
            ->whereNotNull('opening_at')
            ->where('opening_at', '<=', now())
            ->chunkById(50, function ($tenders) use (&$count): void {
                foreach ($tenders as $tender) {
                    $from = $tender->status;

                    DB::transaction(function () use ($tender, $from): void {
                        $tender->forceFill([
                            'status' => TradeTender::STATUS_EVALUATING,
                            'opened_at' => now(),
                            'closed_at' => $tender->closed_at ?? now(),
                        ])->save();

                        $tender->bids()
                            ->where('status', TradeTenderBid::STATUS_SUBMITTED)
                            ->whereNull('opened_at')
                            ->update(['opened_at' => now(), 'updated_at' => now()]);

                        $this->audit->record(
                            $tender,
                            'tender.opened',
                            null,
                            (int) $tender->agency_org_id,
                            $from,
                            TradeTender::STATUS_EVALUATING,
                            null,
                            [
                                'automatic' => true,
                                'bid_ids' => $tender->bids()->pluck('id')->map(fn ($id) => (int) $id)->all(),
                            ],
                        );
                    });

                    $this->notifyBidders(
                        $tender,
                        'trade.tender_opened',
                        'Tender bids opened',
                        'Bids for '.$tender->title.' have been opened for evaluation.',
                    );

                    $count++;
                }
            });

        return $count;
    }

    public function cancel(User $actor, TradeTender $tender, ?string $reason = null): TradeTender
    {
        $agency = $this->agency($tender);

        abort_if(
            ! $this->access->canApprove($actor, $agency) && ! $this->access->isAdmin($actor),
            403,
            'Only an agency approver can cancel a tender.',
        );

        if (in_array($tender->status, [TradeTender::STATUS_AWARDED, TradeTender::STATUS_CANCELLED], true)) {
            throw ValidationException::withMessages([
                'tender' => ['This tender can no longer be cancelled.'],
            ]);
        }

        if ($reason === null || trim($reason) === '') {
            throw ValidationException::withMessages([
                'reason' => ['Record a cancellation reason for the audit trail.'],
            ]);
        }

        $from = $tender->status;

        $tender = DB::transaction(function () use ($actor, $tender, $reason, $from): TradeTender {
            $tender->forceFill([
                'status' => TradeTender::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancel_reason' => $reason,
            ])->save();

            $tender->bids()
                ->whereNotIn('status', [TradeTenderBid::STATUS_WON, TradeTenderBid::STATUS_LOST])
                ->update(['status' => TradeTenderBid::STATUS_LOST, 'updated_at' => now()]);

            $this->audit->record($tender, 'tender.cancelled', $actor, (int) $tender->agency_org_id, $from, $tender->status, $reason);

            return $tender;
        });

        $this->notifyBidders(
            $tender,
            'trade.tender_cancelled',
            'Tender cancelled',
            $tender->title.' was cancelled. Reason: '.$reason,
        );

        return $tender->refresh();
    }

    public function askClarification(User $actor, TradeTender $tender, string $question, ?TradeOrganization $supplier = null): TradeTenderClarification
    {
        if (! $tender->isPublic()) {
            throw ValidationException::withMessages([
                'tender' => ['Clarifications are available once the tender is published.'],
            ]);
        }

        if ($supplier !== null) {
            $this->access->member($actor, $supplier);
        }

        $question = trim($question);

        if ($question === '') {
            throw ValidationException::withMessages([
                'question' => ['Write the question you want the agency to answer.'],
            ]);
        }

        $clarification = $tender->clarifications()->create([
            'asked_by_user_id' => $actor->id,
            'asked_by_org_id' => $supplier?->id,
            'question' => $question,
            'is_public' => true,
        ]);

        $this->audit->record($tender, 'tender.clarification_asked', $actor, $supplier?->id, null, $tender->status, null, [
            'clarification_id' => $clarification->id,
        ]);

        $this->notifications->notifyMany(
            $this->access->activeUserIds((int) $tender->agency_org_id),
            'trade.tender_clarification',
            'Tender clarification received',
            'A supplier asked: '.Str::limit($question, 120),
            ['trade_tender_id' => $tender->id, 'trade_tender_clarification_id' => $clarification->id],
        );

        return $clarification;
    }

    public function answerClarification(User $actor, TradeTender $tender, TradeTenderClarification $clarification, string $answer): TradeTenderClarification
    {
        $this->assertManager($actor, $tender);

        if ((int) $clarification->tender_id !== (int) $tender->id) {
            abort(404);
        }

        $answer = trim($answer);

        if ($answer === '') {
            throw ValidationException::withMessages([
                'answer' => ['Write the agency answer before publishing it.'],
            ]);
        }

        $clarification->forceFill([
            'answer' => $answer,
            'answered_by' => $actor->id,
            'answered_at' => now(),
        ])->save();

        $this->audit->record($tender, 'tender.clarification_answered', $actor, (int) $tender->agency_org_id, null, $tender->status, null, [
            'clarification_id' => $clarification->id,
        ]);

        if ($clarification->asked_by_user_id !== null) {
            $this->notifications->notify(
                (int) $clarification->asked_by_user_id,
                'trade.tender_clarification_answered',
                'Tender clarification answered',
                'The agency answered your question on '.$tender->title.'.',
                ['trade_tender_id' => $tender->id, 'trade_tender_clarification_id' => $clarification->id],
            );
        }

        return $clarification->refresh();
    }

    public function agency(TradeTender $tender): TradeOrganization
    {
        $agency = TradeOrganization::query()->find($tender->agency_org_id);

        abort_if($agency === null, 422, 'The procuring agency is no longer available.');

        return $agency;
    }

    private function assertAgency(User $actor, TradeOrganization $agency): void
    {
        abort_if(
            ! $this->access->isGovernmentOrg($agency),
            422,
            'Only government agencies can publish tenders.',
        );

        abort_if(
            ! $this->access->canManageTender($actor, $agency) && ! $this->access->isAdmin($actor),
            403,
            'Only agency procurement staff can manage tenders.',
        );
    }

    private function assertManager(User $actor, TradeTender $tender): void
    {
        $agency = $this->agency($tender);

        abort_if(
            ! $this->access->canManageTender($actor, $agency) && ! $this->access->isAdmin($actor),
            403,
            'Only agency procurement staff can manage this tender.',
        );
    }

    /**
     * @param  array<string, mixed>|null  $criteria
     * @return array<string, int>|null
     */
    private function criteria(mixed $criteria, string $method): ?array
    {
        if ($method === TradeTender::EVALUATION_LOWEST_PRICE) {
            return null;
        }

        if (! is_array($criteria) || $criteria === []) {
            throw ValidationException::withMessages([
                'evaluation_criteria' => ['Provide technical and price weights that sum to 100.'],
            ]);
        }

        $normalized = [];

        foreach (['technical', 'price'] as $key) {
            $value = (int) ($criteria[$key] ?? 0);

            if ($value < 0 || $value > 100) {
                throw ValidationException::withMessages([
                    "evaluation_criteria.$key" => ['Weights must be between 0 and 100.'],
                ]);
            }

            $normalized[$key] = $value;
        }

        if (array_sum($normalized) !== 100) {
            throw ValidationException::withMessages([
                'evaluation_criteria' => ['Technical and price weights must sum to exactly 100.'],
            ]);
        }

        return $normalized;
    }

    private function futureDate(mixed $value, string $field): Carbon
    {
        if ($value === null || $value === '') {
            throw ValidationException::withMessages([
                $field => ['This date is required.'],
            ]);
        }

        $date = Carbon::parse($value);

        if ($date->isPast()) {
            throw ValidationException::withMessages([
                $field => ['This date must be in the future.'],
            ]);
        }

        return $date;
    }

    /**
     * @param  list<array<string, mixed>>|null  $lots
     * @return list<array<string, mixed>>
     */
    private function normalizeLots(mixed $lots): array
    {
        if (! is_array($lots) || $lots === []) {
            throw ValidationException::withMessages([
                'lots' => ['Add at least one lot to the tender.'],
            ]);
        }

        if (count($lots) > $this->maxLots()) {
            throw ValidationException::withMessages([
                'lots' => ['A tender can contain at most '.$this->maxLots().' lots.'],
            ]);
        }

        $normalized = [];
        $seen = [];

        foreach (array_values($lots) as $index => $lot) {
            $lotNo = (int) ($lot['lot_no'] ?? $index + 1);

            if ($lotNo < 1 || isset($seen[$lotNo])) {
                throw ValidationException::withMessages([
                    "lots.$index.lot_no" => ['Each lot needs a unique number of at least 1.'],
                ]);
            }

            $seen[$lotNo] = true;
            $normalized[] = $this->normalizeLot($lot, $lotNo);
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $lot
     * @return array<string, mixed>
     */
    private function normalizeLot(array $lot, int $lotNo): array
    {
        $title = trim((string) ($lot['title'] ?? ''));
        $quantity = (int) ($lot['quantity'] ?? 0);

        if ($title === '') {
            throw ValidationException::withMessages([
                "lots.$lotNo.title" => ['Each lot needs a title.'],
            ]);
        }

        if ($quantity < 1) {
            throw ValidationException::withMessages([
                "lots.$lotNo.quantity" => ['Each lot needs a quantity of at least 1.'],
            ]);
        }

        return [
            'lot_no' => $lotNo,
            'title' => $title,
            'description' => $lot['description'] ?? null,
            'quantity' => $quantity,
            'unit' => $lot['unit'] ?? null,
            'budget' => isset($lot['budget']) ? max(0, (int) $lot['budget']) : null,
            'specs' => $lot['specs'] ?? null,
            'delivery_at' => isset($lot['delivery_at']) ? Carbon::parse($lot['delivery_at']) : null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $lots
     */
    private function writeLots(TradeTender $tender, array $lots): void
    {
        $tender->lots()->delete();

        foreach ($lots as $lot) {
            $tender->lots()->create($lot);
        }
    }

    private function notifyBidders(TradeTender $tender, string $type, string $title, string $body): void
    {
        $tender->bids()
            ->whereIn('status', [TradeTenderBid::STATUS_SUBMITTED, TradeTenderBid::STATUS_SHORTLISTED, TradeTenderBid::STATUS_WON])
            ->pluck('supplier_org_id')
            ->unique()
            ->each(function ($organizationId) use ($tender, $type, $title, $body): void {
                $this->notifications->notifyMany(
                    $this->access->activeUserIds((int) $organizationId),
                    $type,
                    $title,
                    $body,
                    ['trade_tender_id' => $tender->id],
                );
            });
    }

    private function nextNumber(): string
    {
        do {
            $number = 'TRD-'.now()->format('ymd').'-'.strtoupper(Str::random(6));
        } while (TradeTender::query()->where('number', $number)->exists());

        return $number;
    }
}
