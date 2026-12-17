<?php

namespace App\Modules\Jobs\Services;

use App\Modules\Jobs\Models\Gig;
use App\Modules\Jobs\Models\GigApplication;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * The micro-gig board: a stated wage for a day's work, funded before it is posted.
 *
 * Nothing here invents money. Publishing moves wage x slots out of the poster's
 * wallet into the gig clearing account; releasing moves one wage back out to the
 * member who did the work; closing returns whatever the poster never spent. The
 * three numbers live on the gig row, so "what is still held" is always a
 * subtraction and a double payment has nowhere to hide.
 *
 * The worker is the one the guardrails protect: the wage only appears once the
 * money is actually held, a finished job pays out by itself if the poster goes
 * quiet, and a cancelled job still pays anyone who already marked the work done.
 */
class GigBoardService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly NotificationService $notifications,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('atutu.jobs.gigs.enabled', true);
    }

    public function requiresApproval(): bool
    {
        return (bool) config('atutu.jobs.gigs.require_approval', false);
    }

    public function currency(): string
    {
        return (string) config('atutu.wallet.currency', 'ATT');
    }

    public function maxSlots(): int
    {
        return max(1, (int) config('atutu.jobs.gigs.max_slots', 5));
    }

    public function listLimit(): int
    {
        return max(1, min(50, (int) config('atutu.jobs.gigs.list_limit', 25)));
    }

    /**
     * Work on the board right now, soonest first.
     *
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function browse(User $user, array $filters = []): array
    {
        $applied = GigApplication::query()
            ->where('worker_user_id', $user->id)
            ->pluck('status', 'gig_id');

        return $this->query($filters)
            ->with('poster:id,name,username')
            ->orderBy('duty_on')
            ->orderBy('id')
            ->limit($this->listLimit())
            ->get()
            ->map(fn (Gig $gig): array => $this->card($gig, $applied->get($gig->id)))
            ->all();
    }

    /**
     * Jobs the member posted, newest first, with who has asked.
     *
     * @return list<array<string, mixed>>
     */
    public function posted(User $user, ?string $status = null): array
    {
        return Gig::query()
            ->forUser($user->id)
            ->when($status !== null, fn (Builder $query) => $query->where('status', $status))
            ->with('poster:id,name,username')
            ->withCount(['applications as pending_count' => fn (Builder $query) => $query->where('status', GigApplication::STATUS_SUBMITTED)])
            ->withCount(['applications as payable_count' => fn (Builder $query) => $query->whereIn('status', GigApplication::WAITING_STATUSES)])
            ->orderByDesc('id')
            ->limit($this->listLimit())
            ->get()
            ->map(fn (Gig $gig): array => $this->postedCard($gig))
            ->all();
    }

    /**
     * Work the member asked for or was given.
     *
     * @return list<array<string, mixed>>
     */
    public function taken(User $user, ?string $status = null): array
    {
        return GigApplication::query()
            ->forUser($user->id)
            ->when($status !== null, fn (Builder $query) => $query->where('status', $status))
            ->with('gig:id,poster_user_id,title,category,area,wage_amount,wage_currency,wage_unit,duty_on,status,filled_slots,slots')
            ->with('gig.poster:id,name,username')
            ->orderByDesc('id')
            ->limit($this->listLimit())
            ->get()
            ->map(fn (GigApplication $application): array => [
                'id' => $application->id,
                'status' => $application->status,
                'message' => $application->message,
                'payout_amount' => (int) $application->payout_amount,
                'currency' => (string) ($application->gig->wage_currency ?? $this->currency()),
                'accepted_at' => $application->accepted_at?->toIso8601String(),
                'work_done_at' => $application->work_done_at?->toIso8601String(),
                'released_at' => $application->released_at?->toIso8601String(),
                'rating' => $application->rating === null ? null : (int) $application->rating,
                'gig' => $application->gig === null ? null : $this->card($application->gig, $application->status),
            ])
            ->all();
    }

    /**
     * What the board has paid the member and what is still owed to them.
     *
     * @return array{currency: string, earned_total: int, earned_month: int, awaiting_release: int, awaiting_count: int, paid_count: int}
     */
    public function earned(User $user): array
    {
        $rows = GigApplication::query()
            ->forUser($user->id)
            ->whereIn('status', [GigApplication::STATUS_ACCEPTED, GigApplication::STATUS_DONE, GigApplication::STATUS_RELEASED])
            ->get(['status', 'payout_amount', 'released_at']);

        $earned = 0;
        $month = 0;
        $awaiting = 0;

        foreach ($rows as $row) {
            $amount = (int) $row->payout_amount;

            if ($row->status === GigApplication::STATUS_RELEASED) {
                $earned += $amount;

                if ($row->released_at !== null && $row->released_at->greaterThanOrEqualTo(now()->startOfMonth())) {
                    $month += $amount;
                }
            } else {
                $awaiting += $amount;
            }
        }

        return [
            'currency' => $this->currency(),
            'earned_total' => $earned,
            'earned_month' => $month,
            'awaiting_release' => $awaiting,
            'awaiting_count' => $rows->where('status', '!=', GigApplication::STATUS_RELEASED)->count(),
            'paid_count' => $rows->where('status', GigApplication::STATUS_RELEASED)->count(),
        ];
    }

    /**
     * Finished work the member has to pay for — the cockpit badge.
     */
    public function releasesWaiting(User $user): int
    {
        return GigApplication::query()
            ->whereHas('gig', fn (Builder $query) => $query->where('poster_user_id', $user->id))
            ->where('status', GigApplication::STATUS_DONE)
            ->count();
    }

    /**
     * Applications waiting on the member's yes.
     */
    public function applicationsWaiting(User $user): int
    {
        return GigApplication::query()
            ->where('status', GigApplication::STATUS_SUBMITTED)
            ->whereHas('gig', fn (Builder $query) => $query->where('poster_user_id', $user->id)->where('status', Gig::STATUS_OPEN))
            ->count();
    }

    public function show(User $user, Gig $gig): array
    {
        $gig->load('poster:id,name,username,phone');

        $isPoster = $gig->poster_user_id === $user->id;
        $mine = GigApplication::query()
            ->where('gig_id', $gig->id)
            ->where('worker_user_id', $user->id)
            ->first();

        return array_merge($this->postedCard($gig), [
            'description' => $gig->description,
            'latitude' => $gig->latitude === null ? null : (float) $gig->latitude,
            'longitude' => $gig->longitude === null ? null : (float) $gig->longitude,
            'poster' => [
                'id' => (int) $gig->poster->id,
                'name' => (string) $gig->poster->name,
                'username' => $gig->poster->username,
                'is_me' => $isPoster,
            ],
            'my_application' => $mine === null ? null : [
                'id' => (int) $mine->id,
                'status' => $mine->status,
                'payout_amount' => (int) $mine->payout_amount,
                'can_withdraw' => $mine->status === GigApplication::STATUS_SUBMITTED,
                'can_mark_done' => $mine->status === GigApplication::STATUS_ACCEPTED,
            ],
            'applications' => $isPoster
                ? $gig->applications()->with('worker:id,name,username')->orderByDesc('id')->get()
                    ->map(fn (GigApplication $application): array => [
                        'id' => (int) $application->id,
                        'status' => $application->status,
                        'message' => $application->message,
                        'payout_amount' => (int) $application->payout_amount,
                        'can_accept' => $gig->status === Gig::STATUS_OPEN && $gig->hasSlot() && $application->status === GigApplication::STATUS_SUBMITTED,
                        'can_release' => $application->status === GigApplication::STATUS_DONE,
                        'work_done_at' => $application->work_done_at?->toIso8601String(),
                        'released_at' => $application->released_at?->toIso8601String(),
                        'worker' => [
                            'id' => (int) $application->worker->id,
                            'name' => (string) $application->worker->name,
                            'username' => $application->worker->username,
                        ],
                    ])
                    ->all()
                : [],
        ]);
    }

    /**
     * Put a day's work on the board and freeze the wage bill for it.
     *
     * @param  array<string, mixed>  $input
     */
    public function post(User $poster, array $input): Gig
    {
        $this->assertEnabled();

        $wage = (int) ($input['wage_amount'] ?? 0);
        $slots = max(1, min($this->maxSlots(), (int) ($input['slots'] ?? 1)));
        $dutyOn = Carbon::parse((string) ($input['duty_on'] ?? 'today'))->startOfDay();

        if ($wage < (int) config('atutu.jobs.gigs.min_wage', 500)) {
            throw ValidationException::withMessages([
                'wage_amount' => ['That wage is too small to hold in escrow.'],
            ]);
        }

        if ($wage > (int) config('atutu.jobs.gigs.max_wage', 250000)) {
            throw ValidationException::withMessages([
                'wage_amount' => ['A gig wage cannot be above '.number_format((int) config('atutu.jobs.gigs.max_wage', 250000)).' per person.'],
            ]);
        }

        if ($dutyOn->greaterThan(now()->startOfDay()->addDays((int) config('atutu.jobs.gigs.max_days_ahead', 30)))) {
            throw ValidationException::withMessages([
                'duty_on' => ['A gig is for work that is coming up, not a month out.'],
            ]);
        }

        $currency = $this->currency();
        $held = $wage * $slots;

        $gig = DB::transaction(function () use ($poster, $input, $wage, $slots, $dutyOn, $currency, $held): Gig {
            $transaction = $this->wallets->debit(
                $poster,
                $held,
                WalletTransaction::REASON_GIG_ESCROW,
                null,
                'Gig escrow: '.trim((string) ($input['title'] ?? 'Day work')),
            );

            $gig = Gig::query()->create([
                'poster_user_id' => $poster->id,
                'title' => trim((string) $input['title']),
                'description' => filled((string) ($input['description'] ?? '')) ? trim((string) $input['description']) : null,
                'category' => (string) ($input['category'] ?? Gig::CATEGORY_OTHER),
                'area' => filled((string) ($input['area'] ?? '')) ? trim((string) $input['area']) : null,
                'latitude' => $input['latitude'] ?? null,
                'longitude' => $input['longitude'] ?? null,
                'wage_amount' => $wage,
                'wage_currency' => $currency,
                'wage_unit' => (string) ($input['wage_unit'] ?? Gig::WAGE_JOB),
                'duration_hours' => filled($input['duration_hours'] ?? null) ? (int) $input['duration_hours'] : null,
                'slots' => $slots,
                'duty_on' => $dutyOn->toDateString(),
                'starts_at' => filled($input['starts_at'] ?? null) ? (string) $input['starts_at'] : null,
                'status' => $this->requiresApproval() ? Gig::STATUS_PENDING : Gig::STATUS_OPEN,
                'escrow_amount' => $held,
                'escrow_status' => Gig::ESCROW_HELD,
                'escrow_transaction_id' => $transaction->id,
            ]);

            return $gig;
        });

        $this->notifications->notify(
            $poster,
            'gig.posted',
            $gig->status === Gig::STATUS_PENDING ? 'Gig sent for review' : 'Gig is on the board',
            $gig->status === Gig::STATUS_PENDING
                ? $gig->title.' goes live once we have checked the wage.'
                : number_format($gig->escrow_amount).' is held until you pay your worker.',
            ['gig_id' => $gig->id],
        );

        return $gig;
    }

    /**
     * A member asks for a slot. The poster's money is already held, so applying
     * can never promise the worker something that is not there.
     */
    public function apply(User $worker, Gig $gig, ?string $message = null): GigApplication
    {
        $this->assertEnabled();

        if ($gig->poster_user_id === $worker->id) {
            throw ValidationException::withMessages([
                'gig' => ['You posted this job.'],
            ]);
        }

        if (! $gig->isOpenForApplications()) {
            throw ValidationException::withMessages([
                'gig' => ['This job is not taking people any more.'],
            ]);
        }

        $application = GigApplication::query()->firstOrCreate(
            ['gig_id' => $gig->id, 'worker_user_id' => $worker->id],
            ['message' => filled((string) ($message ?? '')) ? trim((string) $message) : null],
        );

        if (! $application->wasRecentlyCreated) {
            throw ValidationException::withMessages([
                'gig' => ['You already asked about this job.'],
            ]);
        }

        $this->notifications->notify(
            $gig->poster_user_id,
            'gig.application',
            'Someone wants your job',
            $worker->name.' asked to take '.$gig->title.' on '.$gig->duty_on->format('j M').'.',
            ['gig_id' => $gig->id, 'application_id' => $application->id],
        );

        return $application;
    }

    public function withdraw(GigApplication $application, User $worker): GigApplication
    {
        $this->guardWorker($application, $worker);

        if ($application->status !== GigApplication::STATUS_SUBMITTED) {
            throw ValidationException::withMessages([
                'application' => ['Only an unanswered request can be pulled back.'],
            ]);
        }

        $application->forceFill(['status' => GigApplication::STATUS_WITHDRAWN])->save();

        return $application;
    }

    /**
     * Give a slot to the member who asked. The wage for that slot is frozen onto
     * the row here, so a poster editing nothing later cannot change what is owed.
     */
    public function accept(GigApplication $application, User $poster): GigApplication
    {
        $this->guardPoster($application, $poster);

        $gig = $application->gig;

        if ($gig->status !== Gig::STATUS_OPEN || ! $gig->hasSlot()) {
            throw ValidationException::withMessages([
                'application' => ['Every place on this job is taken.'],
            ]);
        }

        if ($application->status !== GigApplication::STATUS_SUBMITTED) {
            throw ValidationException::withMessages([
                'application' => ['That request has already been answered.'],
            ]);
        }

        DB::transaction(function () use ($application, $gig): void {
            $application->forceFill([
                'status' => GigApplication::STATUS_ACCEPTED,
                'payout_amount' => (int) $gig->wage_amount,
                'accepted_at' => now(),
            ])->save();

            $gig->forceFill([
                'filled_slots' => $gig->filled_slots + 1,
                'status' => $gig->filled_slots + 1 >= $gig->slots ? Gig::STATUS_WORKING : $gig->status,
            ])->save();
        });

        $this->notifications->notify(
            $application->worker_user_id,
            'gig.accepted',
            'You have the job',
            $gig->title.' on '.$gig->duty_on->format('j M').'. Mark it done when you finish and '.number_format((int) $gig->wage_amount).' is paid to your wallet.',
            ['gig_id' => $gig->id, 'application_id' => $application->id],
        );

        return $application->refresh();
    }

    public function decline(GigApplication $application, User $poster): GigApplication
    {
        $this->guardPoster($application, $poster);

        if ($application->status !== GigApplication::STATUS_SUBMITTED) {
            throw ValidationException::withMessages([
                'application' => ['That request has already been answered.'],
            ]);
        }

        $application->forceFill(['status' => GigApplication::STATUS_DECLINED])->save();

        $this->notifications->notify(
            $application->worker_user_id,
            'gig.declined',
            'A gig request was not taken',
            $application->gig->title.' went to someone else.',
            ['gig_id' => $application->gig_id, 'application_id' => $application->id],
        );

        return $application;
    }

    /**
     * The worker says the day is done. This starts the clock the poster has to
     * answer on, after which the money moves without them.
     */
    public function markDone(GigApplication $application, User $worker): GigApplication
    {
        $this->guardWorker($application, $worker);

        if ($application->status !== GigApplication::STATUS_ACCEPTED) {
            throw ValidationException::withMessages([
                'application' => ['You are not working this job yet.'],
            ]);
        }

        $application->forceFill([
            'status' => GigApplication::STATUS_DONE,
            'work_done_at' => now(),
        ])->save();

        $this->notifications->notify(
            $application->gig->poster_user_id,
            'gig.done',
            'Gig work finished',
            $worker->name.' says '.$application->gig->title.' is done. Release the wage or tell us why not.',
            ['gig_id' => $application->gig_id, 'application_id' => $application->id],
        );

        return $application;
    }

    /**
     * Pay one finished application out of the hold.
     *
     * Only the poster or an admin may ask for it, and the amount is whatever the
     * accept step froze onto the row, never a number supplied at release time.
     */
    public function release(GigApplication $application, User $actor): GigApplication
    {
        if ($actor->id !== $application->gig->poster_user_id && ! $actor->is_admin) {
            throw ValidationException::withMessages([
                'application' => ['Only the poster can pay this out.'],
            ]);
        }

        return $this->payOut($application);
    }

    /**
     * Anything finished longer than the grace period ago gets paid whether the
     * poster is watching or not, then the leftover slots are handed back.
     */
    public function autoRelease(): int
    {
        $days = max(0, (int) config('atutu.jobs.gigs.auto_release_days', 3));

        $rows = GigApplication::query()
            ->where('status', GigApplication::STATUS_DONE)
            ->where('work_done_at', '<=', now()->subDays($days))
            ->with('gig')
            ->limit(100)
            ->get();

        $paid = 0;

        foreach ($rows as $application) {
            try {
                $this->payOut($application);
                $paid++;

                $this->notifications->notify(
                    $application->gig->poster_user_id,
                    'gig.released',
                    'A gig paid out on its own',
                    $application->gig->title.' was still marked done, so '.number_format((int) $application->payout_amount).' went to the worker.',
                    ['gig_id' => $application->gig_id, 'application_id' => $application->id],
                );
            } catch (\Throwable $error) {
                Log::warning('Gig auto release failed', [
                    'application' => $application->id,
                    'reason' => $error->getMessage(),
                ]);
            }
        }

        return $paid;
    }

    /**
     * A job whose day has gone by with money still held: pay anyone who finished,
     * return the rest and take it off the board.
     */
    public function expireStale(): int
    {
        $days = max(0, (int) config('atutu.jobs.gigs.expire_after_days', 7));

        $gigs = Gig::query()
            ->live()
            ->where('duty_on', '<=', now()->subDays($days)->toDateString())
            ->limit(50)
            ->get();

        $closed = 0;

        foreach ($gigs as $gig) {
            try {
                $this->close($gig, 'This job passed its date.', $gig->poster_user_id);
                $closed++;
            } catch (\Throwable $error) {
                Log::warning('Gig close failed', [
                    'gig' => $gig->id,
                    'reason' => $error->getMessage(),
                ]);
            }
        }

        return $closed;
    }

    /**
     * Take a job off the board. Finished work is paid before the remainder goes
     * back, so nobody who turned up is left waiting on a cancelled post.
     */
    public function close(Gig $gig, string $reason, int $actorUserId): Gig
    {
        $gig->applications()
            ->where('status', GigApplication::STATUS_SUBMITTED)
            ->update(['status' => GigApplication::STATUS_DECLINED]);

        foreach ($gig->applications()->where('status', GigApplication::STATUS_DONE)->get() as $application) {
            $this->payOut($application->refresh());
        }

        $gig->refresh();
        $held = $gig->heldAmount();

        if ($held > 0) {
            $this->wallets->credit(
                User::query()->findOrFail($gig->poster_user_id),
                $held,
                WalletTransaction::REASON_GIG_REFUND,
                $gig,
                'Unused gig escrow: '.$gig->title,
            );

            $gig->forceFill(['refunded_amount' => $gig->refunded_amount + $held])->save();
        }

        $gig->refresh();
        $settled = $gig->released_amount + $gig->refunded_amount >= $gig->escrow_amount;

        $gig->forceFill([
            'status' => $gig->status === Gig::STATUS_PENDING ? Gig::STATUS_CANCELLED : Gig::STATUS_CLOSED,
            'escrow_status' => $settled ? Gig::ESCROW_SETTLED : Gig::ESCROW_PARTIAL,
            'closed_at' => now(),
            'close_reason' => mb_substr(trim($reason), 0, 280),
        ])->save();

        if ($actorUserId !== $gig->poster_user_id) {
            $this->notifications->notify(
                $actorUserId,
                'gig.closed',
                'A gig was closed',
                $gig->title.': '.$gig->close_reason,
                ['gig_id' => $gig->id],
            );
        }

        return $gig->refresh();
    }

    public function cancel(Gig $gig, User $actor, ?string $reason = null): Gig
    {
        $this->guardPosterOf($gig, $actor);

        if (! in_array($gig->status, [Gig::STATUS_PENDING, Gig::STATUS_OPEN, Gig::STATUS_WORKING], true)) {
            throw ValidationException::withMessages([
                'gig' => ['That job is already finished.'],
            ]);
        }

        return $this->close($gig, $reason ?: 'Cancelled by the poster.', (int) $actor->id);
    }

    /**
     * Approve a held job onto the board.
     */
    public function approve(Gig $gig, User $admin): Gig
    {
        if ($gig->status !== Gig::STATUS_PENDING) {
            throw ValidationException::withMessages([
                'gig' => ['That job is not waiting for review.'],
            ]);
        }

        $gig->forceFill([
            'status' => Gig::STATUS_OPEN,
            'reviewed_by' => $admin->id,
            'reviewed_at' => now(),
            'review_note' => null,
        ])->save();

        $this->notifications->notify(
            $gig->poster_user_id,
            'gig.live',
            'Your gig is on the board',
            $gig->title.' is live and holding '.number_format($gig->escrow_amount).'.',
            ['gig_id' => $gig->id],
        );

        return $gig;
    }

    public function reject(Gig $gig, User $admin, string $note): Gig
    {
        if ($gig->status !== Gig::STATUS_PENDING) {
            throw ValidationException::withMessages([
                'gig' => ['That job is not waiting for review.'],
            ]);
        }

        $gig->forceFill([
            'reviewed_by' => $admin->id,
            'reviewed_at' => now(),
            'review_note' => mb_substr(trim($note), 0, 280),
        ])->save();

        return $this->close($gig, $note, (int) $admin->id);
    }

    /**
     * Rate the worker once their money has been paid.
     */
    public function rate(GigApplication $application, User $poster, int $stars, ?string $note = null): GigApplication
    {
        $this->guardPoster($application, $poster);

        if ($application->status !== GigApplication::STATUS_RELEASED) {
            throw ValidationException::withMessages([
                'rating' => ['Pay the worker before rating them.'],
            ]);
        }

        if ($application->rating !== null) {
            throw ValidationException::withMessages([
                'rating' => ['You already rated this job.'],
            ]);
        }

        $application->forceFill([
            'rating' => max(1, min(5, $stars)),
            'rating_note' => filled((string) ($note ?? '')) ? mb_substr(trim((string) $note), 0, 280) : null,
        ])->save();

        $application->gig->forceFill([
            'ratings_count' => $application->gig->ratings_count + 1,
            'rating_total' => $application->gig->rating_total + max(1, min(5, $stars)),
        ])->save();

        return $application;
    }

    /**
     * @return array<string, mixed>
     */
    private function card(Gig $gig, ?string $myStatus): array
    {
        return [
            'id' => (int) $gig->id,
            'title' => (string) $gig->title,
            'category' => (string) $gig->category,
            'area' => $gig->area,
            'wage_amount' => (int) $gig->wage_amount,
            'currency' => (string) $gig->wage_currency,
            'wage_unit' => (string) $gig->wage_unit,
            'duration_hours' => $gig->duration_hours === null ? null : (int) $gig->duration_hours,
            'duty_on' => $gig->duty_on?->toDateString(),
            'starts_at' => $gig->starts_at,
            'slots' => (int) $gig->slots,
            'filled_slots' => (int) $gig->filled_slots,
            'status' => (string) $gig->status,
            'can_apply' => $gig->isOpenForApplications() && $myStatus === null,
            'my_application' => $myStatus,
            'poster' => [
                'id' => (int) $gig->poster->id,
                'name' => (string) $gig->poster->name,
                'username' => $gig->poster->username,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function postedCard(Gig $gig): array
    {
        return array_merge($this->card($gig, null), [
            'held_amount' => $gig->heldAmount(),
            'released_amount' => (int) $gig->released_amount,
            'refunded_amount' => (int) $gig->refunded_amount,
            'escrow_status' => (string) $gig->escrow_status,
            'closed_at' => $gig->closed_at?->toIso8601String(),
            'close_reason' => $gig->close_reason,
            'review_note' => $gig->review_note,
            'rating_average' => $gig->ratingAverage(),
            'pending_count' => (int) ($gig->getAttribute('pending_count') ?? 0),
            'payable_count' => (int) ($gig->getAttribute('payable_count') ?? 0),
        ]);
    }

    /**
     * @return Builder<Gig>
     */
    private function query(array $filters): Builder
    {
        return Gig::query()
            ->live()
            ->where('duty_on', '>=', now()->startOfDay()->toDateString())
            ->when(filled($filters['category'] ?? null), fn (Builder $query) => $query->where('category', (string) $filters['category']))
            ->when(filled($filters['q'] ?? null), function (Builder $query) use ($filters): void {
                $term = '%'.str_replace(['%', '_'], ['\%', '\_'], (string) $filters['q']).'%';

                $query->where(fn (Builder $inner) => $inner->where('title', 'like', $term)
                    ->orWhere('area', 'like', $term)
                    ->orWhere('description', 'like', $term));
            });
    }

    private function payOut(GigApplication $application): GigApplication
    {
        if ($application->status === GigApplication::STATUS_RELEASED) {
            return $application;
        }

        if (! in_array($application->status, [GigApplication::STATUS_ACCEPTED, GigApplication::STATUS_DONE], true)) {
            throw ValidationException::withMessages([
                'application' => ['Only accepted work can be paid.'],
            ]);
        }

        $application->loadMissing('gig');
        $gig = $application->gig;
        $amount = (int) ($application->payout_amount ?: $gig->wage_amount);

        if ($amount <= 0) {
            throw ValidationException::withMessages([
                'application' => ['There is no wage held for this job.'],
            ]);
        }

        if ($amount > $gig->heldAmount()) {
            throw ValidationException::withMessages([
                'application' => ['The hold does not cover this wage.'],
            ]);
        }

        DB::transaction(function () use ($application, $gig, $amount): void {
            $fresh = Gig::query()->lockForUpdate()->findOrFail($gig->id);
            $locked = GigApplication::query()->lockForUpdate()->findOrFail($application->id);

            if ($locked->status === GigApplication::STATUS_RELEASED) {
                return;
            }

            if ($amount > $fresh->heldAmount()) {
                throw ValidationException::withMessages([
                    'application' => ['The hold does not cover this wage.'],
                ]);
            }

            $transaction = $this->wallets->credit(
                User::query()->findOrFail($locked->worker_user_id),
                $amount,
                WalletTransaction::REASON_GIG_EARNING,
                $fresh,
                'Gig wage: '.$fresh->title,
            );

            $locked->forceFill([
                'status' => GigApplication::STATUS_RELEASED,
                'payout_amount' => $amount,
                'wallet_transaction_id' => $transaction->id,
                'released_at' => now(),
            ])->save();

            $fresh->forceFill([
                'released_amount' => $fresh->released_amount + $amount,
                'escrow_status' => Gig::ESCROW_PARTIAL,
            ])->save();
        });

        $application->refresh();

        $this->notifications->notify(
            $application->worker_user_id,
            'gig.paid',
            'Gig wage paid',
            number_format($amount).' is in your Atutu wallet for '.$application->gig->title.'.',
            ['gig_id' => $application->gig_id, 'application_id' => $application->id],
        );

        return $application;
    }

    private function assertEnabled(): void
    {
        if (! $this->enabled()) {
            throw ValidationException::withMessages([
                'gig' => ['The gig board is paused right now.'],
            ]);
        }
    }

    private function guardWorker(GigApplication $application, User $worker): void
    {
        if ($application->worker_user_id !== $worker->id) {
            abort(403);
        }

        $application->loadMissing('gig');
    }

    private function guardPoster(GigApplication $application, User $poster): void
    {
        $application->loadMissing('gig');

        $this->guardPosterOf($application->gig, $poster);
    }

    private function guardPosterOf(Gig $gig, User $poster): void
    {
        if ($gig->poster_user_id !== $poster->id && ! $poster->is_admin) {
            abort(403);
        }
    }
}
