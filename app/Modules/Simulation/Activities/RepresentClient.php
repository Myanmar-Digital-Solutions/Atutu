<?php

namespace App\Modules\Simulation\Activities;

use App\Modules\HireMe\Models\HireProfile;
use App\Modules\Legal\Models\LegalCategory;
use App\Modules\Legal\Models\LegalMatter;
use App\Modules\Legal\Models\LegalUpdate;
use App\Modules\Legal\Services\LegalService;
use App\Modules\Simulation\Activities\Concerns\Townsquare;
use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Support\ActivityOutcome;
use App\Modules\Simulation\Support\Needs;
use App\Modules\Simulation\Support\SimContext;

/**
 * A lawyer works the file they hold.
 *
 * A day at the practice has two halves. When nothing is on the books, a neighbour
 * brings a dispute, leaves the retainer with the platform and a matter opens. On
 * every visit after that the lawyer adds to the diary — a filing, a hearing in the
 * list, a note for the client — until the case is settled or judged and the
 * retainer is released. Both halves go through LegalService, so the escrow, the
 * notifications and the ledger legs are the same ones a member's screen drives.
 */
class RepresentClient extends SimActivity
{
    use Townsquare;

    /** @var list<string> */
    private const DISPUTES = [
        'The fence that crossed the boundary at Hlegu',
        'Six months of rent that never arrived',
        'A delivery order nobody honoured',
        'Wages a former employer keeps promising',
        'A share of the family house no one will sign over',
        'A cheque that bounced on a wholesale order',
    ];

    /** @var list<string> */
    private const FILINGS = [
        'the plaint, admitted by the registrar',
        'the written statement on behalf of the client',
        'the survey plan and the old tax receipts',
        'three witness affidavits',
        'the settlement proposal the other side was served with',
    ];

    /** @var list<string> */
    private const OUTCOMES = [
        'Both sides signed the terms and the court recorded them.',
        'Judgement for the client; the other side has thirty days to comply.',
        'The matter settled at the door of the courtroom, before the bench sat.',
        'The claim was withdrawn once the documents were produced.',
    ];

    public function __construct(private readonly LegalService $legal) {}

    public function key(): string
    {
        return 'work.legal.represent';
    }

    public function title(): string
    {
        return 'work a client matter';
    }

    public function category(): string
    {
        return SimAction::CATEGORY_WORK;
    }

    public function module(): ?string
    {
        return 'legal';
    }

    /**
     * @return list<string>
     */
    public function professions(): array
    {
        return ['lawyer'];
    }

    public function earns(): bool
    {
        return true;
    }

    public function minutes(): int
    {
        return 50;
    }

    /**
     * @return array<string, float>
     */
    public function satisfies(): array
    {
        return [Needs::MONEY => 12, Needs::SOCIAL => 5];
    }

    /**
     * @return array<string, float>
     */
    public function traits(): array
    {
        return ['industrious' => .85, 'punctual' => .8, 'frugal' => .5];
    }

    /**
     * The chambers are open through court hours.
     *
     * @return list<array{0: int, 1: int}>
     */
    public function hours(): array
    {
        return [[9, 18]];
    }

    public function estimateGain(SimCitizen $citizen, SimContext $ctx): int
    {
        return 30000;
    }

    public function blocked(SimCitizen $citizen, SimContext $ctx): ?string
    {
        if ($this->usedToday($citizen, $ctx) >= 2) {
            return 'Nothing left on the list for today.';
        }

        if (! (bool) config('atutu.legal.enabled', true)) {
            return 'Legal practice is switched off here.';
        }

        // An open file needs no one but the lawyer; taking a new one does.
        if ($this->brief($citizen) !== null) {
            return null;
        }

        if (! $this->holdsLicence($citizen)) {
            return 'Not enrolled to practise yet.';
        }

        if ($this->friend($citizen, $ctx)?->user === null) {
            return 'No neighbour needs representation.';
        }

        return LegalCategory::slugs() === [] ? 'No kinds of matter are configured.' : null;
    }

    public function perform(SimCitizen $citizen, SimContext $ctx): ActivityOutcome
    {
        if ($citizen->user === null) {
            return ActivityOutcome::skipped($this->title(), 'No practice to work from.');
        }

        $brief = $this->brief($citizen);

        return $brief === null
            ? $this->openFile($citizen, $ctx)
            : $this->runFile($citizen, $ctx, $brief);
    }

    /**
     * A neighbour instructs the lawyer and the retainer goes into the platform's
     * keeping. A client who cannot cover the minimum is still taken on — pro bono
     * rather than turned away, which is what the profession says it does.
     */
    private function openFile(SimCitizen $citizen, SimContext $ctx): ActivityOutcome
    {
        $client = $this->friend($citizen, $ctx);
        $kinds = array_keys(LegalCategory::slugs());

        if ($client?->user === null || $kinds === []) {
            return ActivityOutcome::skipped($this->title(), 'No one came to the chambers.');
        }

        $kind = (string) $ctx->rng->pick('legal-kind', $kinds);
        $dispute = (string) ($ctx->rng->pick('dispute', self::DISPUTES) ?? self::DISPUTES[0]);

        $matter = $this->legal->openMatter($client->user, [
            'lawyer_id' => (int) $citizen->user_id,
            'kind' => $kind,
            'title' => $dispute,
            'summary' => 'Instructed today: '.$dispute.'.',
            'forum' => LegalCategory::requiresCourt($kind) ? $this->forum($ctx) : null,
            'fee' => $this->retainer($client, $ctx),
        ]);

        return ActivityOutcome::acted(
            title: 'taken on '.$client->user->displayName().'\'s case',
            entityType: LegalMatter::class,
            entityId: $matter->id,
            counterpartyUserId: $client->user_id,
            durationMinutes: $this->minutes(),
            satisfied: $this->satisfies() + [Needs::ENERGY => -6],
            metadata: [
                'matter' => $matter->number,
                'client' => $client->user->displayName(),
                'kind' => $kind,
                'retainer' => (int) $matter->fee,
                'held' => $matter->hasHeldFee(),
            ],
        );
    }

    /**
     * One working visit to an open matter: the next entry in the diary, or the
     * judgement once the file has been worked through.
     */
    private function runFile(SimCitizen $citizen, SimContext $ctx, LegalMatter $matter): ActivityOutcome
    {
        if ((int) $matter->updates_count >= 2) {
            return $this->finishFile($citizen, $ctx, $matter);
        }

        $update = $this->logWork($citizen, $ctx, $matter);

        return ActivityOutcome::acted(
            title: 'worked on '.$matter->title,
            entityType: LegalUpdate::class,
            entityId: $update->id,
            counterpartyUserId: $matter->client_id,
            durationMinutes: $this->minutes(),
            satisfied: $this->satisfies() + [Needs::ENERGY => -5],
            metadata: [
                'matter' => $matter->number,
                'entry' => $update->kind,
                'client' => $matter->client?->displayName(),
            ],
        );
    }

    /**
     * The diary follows the order a real file keeps: the papers go in, the bench
     * fixes a date, and everything after that is a note of what happened.
     */
    private function logWork(SimCitizen $citizen, SimContext $ctx, LegalMatter $matter): LegalUpdate
    {
        if ((int) $matter->updates_count === 0 && $matter->requiresCourt()) {
            $document = (string) ($ctx->rng->pick('filing', self::FILINGS) ?? self::FILINGS[0]);

            return $this->legal->addUpdate($citizen->user, $matter, [
                'kind' => LegalUpdate::KIND_FILING,
                'body' => 'Filed '.$document.'.',
                'court' => $matter->forum ?: $this->forum($ctx),
                'court_case_number' => 'CC/'.$ctx->now->format('Y').'/'.$ctx->rng->between('case', 1, 999),
            ]);
        }

        if ($matter->requiresCourt() && $matter->status !== LegalMatter::STATUS_HEARING) {
            return $this->legal->addUpdate($citizen->user, $matter, [
                'kind' => LegalUpdate::KIND_HEARING,
                'body' => 'The matter is in the list for evidence recording.',
                'court' => $matter->forum ?: $this->forum($ctx),
                'hearing_at' => $ctx->now->copy()->addDays(3)->setTime(10, 0)->toDateTimeString(),
                'appearance' => LegalUpdate::APPEARANCE_IN_PERSON,
            ]);
        }

        return $this->legal->addUpdate($citizen->user, $matter, [
            'kind' => LegalUpdate::KIND_NOTE,
            'body' => 'Saw the client, went through the papers and wrote to the other side.',
        ]);
    }

    private function finishFile(SimCitizen $citizen, SimContext $ctx, LegalMatter $matter): ActivityOutcome
    {
        $outcome = (string) ($ctx->rng->pick('outcome', self::OUTCOMES) ?? self::OUTCOMES[0]);
        $status = $matter->requiresCourt() ? LegalMatter::STATUS_JUDGED : LegalMatter::STATUS_SETTLED;

        $closed = $this->legal->closeMatter($citizen->user, $matter, [
            'status' => $status,
            'outcome' => $outcome,
        ]);

        // The retainer the client left with the platform is what this visit earns.
        $fee = (int) $closed->fee;

        return ActivityOutcome::acted(
            title: 'closed '.$closed->title,
            amount: $fee,
            entityType: LegalMatter::class,
            entityId: $closed->id,
            counterpartyUserId: $closed->client_id,
            durationMinutes: $this->minutes(),
            satisfied: $this->satisfies() + [Needs::ENERGY => -4],
            metadata: [
                'matter' => $closed->number,
                'status' => $status,
                'fee' => $fee,
                'outcome' => $outcome,
            ],
        );
    }

    /**
     * The oldest matter still running, which is the one a practice chases first.
     */
    private function brief(SimCitizen $citizen): ?LegalMatter
    {
        if ($citizen->user === null || ! (bool) config('atutu.legal.enabled', true)) {
            return null;
        }

        return LegalMatter::query()
            ->where('lawyer_id', $citizen->user->id)
            ->active()
            ->oldest('id')
            ->first();
    }

    /**
     * The module only lets an approved lawyer hold a matter, so a citizen without
     * the licence on HireMe! cannot open one either.
     */
    private function holdsLicence(SimCitizen $citizen): bool
    {
        return $citizen->user !== null && HireProfile::query()
            ->where('user_id', $citizen->user->id)
            ->where('profession', HireProfile::PROFESSION_LAWYER)
            ->where('status', HireProfile::STATUS_APPROVED)
            ->exists();
    }

    private function retainer(SimCitizen $client, SimContext $ctx): int
    {
        $asking = $ctx->rng->between('retainer', 15000, 60000);
        $fee = min($asking, $ctx->money->spendable($client));

        return $fee >= (int) config('atutu.legal.fee_min', 1000) ? $fee : 0;
    }

    private function forum(SimContext $ctx): string
    {
        return (string) ($ctx->rng->pick('forum', [
            'Hlegu Township Civil Court',
            'Insein Township Civil Court',
            'Yangon Region Court, Dalkeire',
            'Mingalar Thar Township Civil Court',
        ]) ?? 'Yangon Region Court');
    }
}
