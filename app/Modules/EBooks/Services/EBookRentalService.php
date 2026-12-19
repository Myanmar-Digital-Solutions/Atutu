<?php

namespace App\Modules\EBooks\Services;

use App\Modules\EBooks\Models\EBookFile;
use App\Modules\EBooks\Models\EBookRental;
use App\Modules\EBooks\Models\EBookRentalPlan;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Services\ProductAccessService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Borrowing, and the money that follows it.
 *
 * Two shapes because the store sells both:
 *
 * - `per_title` is paid forward. The member pays for the days up front, and returning the
 *   book early refunds the days left over — the honest version of "I read it in two days".
 * - `club` is paid backward. Titles are taken freely until the fortnight closes, at which
 *   point every book held in that window is billed at its daily rate in a single collection.
 *   This is the published mechanism: rent once, read four, pay every two weeks.
 *
 * Wallet movements reuse the shop's `purchase` and `refund` reasons rather than registering
 * a rental pair. A rental *is* a shop payment against a book — the money lands in the same
 * clearing account a sale does — and the `purpose` metadata keeps the two kinds separable in
 * the ledger without a second set of accounts to reconcile.
 */
class EBookRentalService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly ProductAccessService $access,
        private readonly NotificationService $notifications,
        private readonly EBookEarningService $earnings,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function plans(): array
    {
        return EBookRentalPlan::query()
            ->active()
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->map(fn (EBookRentalPlan $plan): array => $plan->payload())
            ->all();
    }

    /**
     * What borrowing this title would cost, before anyone is charged. The reader sees the
     * rate and the cycle, not just a total, because "37.5 a day" is the advertised number.
     *
     * @return array<string, mixed>
     */
    public function quote(Product $product, ?EBookRentalPlan $plan = null, ?int $days = null): array
    {
        $plan ??= $this->defaultPlan();
        $period = $days === null ? $plan->periodDays() : max(1, $days);

        return [
            'plan' => $plan->payload(),
            'product_id' => (int) $product->id,
            'daily_rate' => round((float) $plan->daily_rate, 2),
            'days' => $period,
            'amount' => $this->chargeFor($plan, $period),
            'cycle_price' => $plan->cyclePrice(),
            'club' => $plan->isClub(),
            'collects_at' => now()->addDays($period)->toIso8601String(),
            'currency' => $plan->currency ?: config('atutu.ebooks.currency', 'MMK'),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function start(User $user, Product $product, array $data = []): EBookRental
    {
        $plan = $this->resolvePlan($data['plan_id'] ?? null);
        $this->assertRentable($user, $product, $plan);

        $days = isset($data['days']) ? max(1, (int) $data['days']) : $plan->periodDays();

        if (! $plan->isClub()) {
            $days = max((int) config('atutu.ebooks.rental.min_days', 1), $days);
        }

        $rental = DB::transaction(function () use ($user, $product, $plan, $days, $data): EBookRental {
            $anchor = $plan->isClub() ? $this->clubAnchor($user) : null;

            /** @var EBookRental $rental */
            $rental = EBookRental::query()->create([
                'user_id' => $user->id,
                'product_id' => $product->id,
                'plan_id' => $plan->id,
                'status' => EBookRental::STATUS_ACTIVE,
                'daily_rate' => (float) $plan->daily_rate,
                // A club title has had nothing billed yet; the window it covers is added at
                // collection. Seeding it with the period would count the fortnight twice.
                'days_billed' => $plan->isClub() ? 0 : $days,
                'amount_billed' => 0,
                'started_at' => now(),
                'ends_at' => $anchor?->ends_at ?? now()->addDays($days),
                'next_bill_at' => $anchor?->next_bill_at ?? now()->addDays($days),
                'auto_renew' => (bool) ($data['auto_renew'] ?? ! $plan->isClub()),
            ]);

            // A per-title rental is prepaid, so the money moves before the file opens. A
            // club title moves on the group's schedule and costs nothing to take.
            $amount = $plan->isClub() ? 0 : $this->chargeFor($plan, $days);

            if ($amount > 0) {
                $this->wallets->debit(
                    $user,
                    $amount,
                    WalletTransaction::REASON_PURCHASE,
                    $rental,
                    'Renting '.$product->name.' for '.$days.' days',
                    [
                        'purpose' => 'ebook_rental',
                        'product_id' => (int) $product->id,
                        'plan_id' => (int) $plan->id,
                        'plan_kind' => $plan->kind,
                        'daily_rate' => round((float) $plan->daily_rate, 2),
                        'days' => $days,
                    ],
                );

                $rental->forceFill([
                    'amount_billed' => $amount,
                    'last_billed_at' => now(),
                ])->save();

                $this->earnings->credit($rental, $amount, 'Borrowing earning for '.$product->name, [
                    'cycle' => 'start',
                    'days' => $days,
                ]);
            }

            return $rental;
        });

        $this->notifications->notify(
            $user,
            'books.rented',
            'Borrowed: '.$product->name,
            $plan->isClub()
                ? 'On your shelf until '.$rental->ends_at->toDateString().'. Charged when the period closes.'
                : $days.' days of reading, paid from your wallet.',
            ['rental_id' => (int) $rental->id, 'product_id' => (int) $product->id],
        );

        return $rental->load(['product', 'plan']);
    }

    /**
     * Buy another cycle on a live rental. Prepaid titles pay now; club titles simply push the
     * group's boundary out, and the same fortnight rule applies to the longer window.
     */
    public function renew(EBookRental $rental, User $actor): EBookRental
    {
        if ($rental->user_id !== $actor->id) {
            abort(404);
        }

        $plan = $rental->plan ?? $this->defaultPlan();
        $days = $plan->periodDays();
        $amount = $this->chargeFor($plan, $days);

        DB::transaction(function () use ($rental, $actor, $plan, $days, $amount): void {
            $locked = EBookRental::query()->lockForUpdate()->findOrFail($rental->getKey());

            $base = $locked->ends_at !== null && $locked->ends_at->isFuture() ? $locked->ends_at : now();

            if (! $plan->isClub() && $amount > 0) {
                $this->wallets->debit(
                    $actor,
                    $amount,
                    WalletTransaction::REASON_PURCHASE,
                    $locked,
                    'Renewing '.$locked->product?->name.' for '.$days.' more days',
                    [
                        'purpose' => 'ebook_rental_renewal',
                        'rental_id' => (int) $locked->id,
                        'product_id' => (int) $locked->product_id,
                        'daily_rate' => round((float) $plan->daily_rate, 2),
                        'days' => $days,
                    ],
                );

                $this->earnings->credit($locked, $amount, 'Borrowing earning for '.($locked->product?->name ?? 'a borrowed title'), [
                    'cycle' => 'renewal',
                    'days' => $days,
                ]);
            }

            $locked->forceFill([
                'status' => EBookRental::STATUS_ACTIVE,
                'ends_at' => $base->copy()->addDays($days),
                'next_bill_at' => $base->copy()->addDays($days),
                'days_billed' => (int) $locked->days_billed + $days,
                'amount_billed' => (int) $locked->amount_billed + ($plan->isClub() ? 0 : $amount),
                'last_billed_at' => $plan->isClub() ? $locked->last_billed_at : now(),
            ])->save();

            if ($plan->isClub()) {
                // The whole club moves together, otherwise one title would close its window
                // while the member is still reading the other three.
                $this->clubRentals($actor)->each(function (EBookRental $sibling) use ($locked): void {
                    if ($sibling->is($locked)) {
                        return;
                    }

                    $sibling->forceFill(['ends_at' => $locked->ends_at, 'next_bill_at' => $locked->next_bill_at])->save();
                });
            }
        });

        return $rental->refresh();
    }

    /**
     * Hand a book back. A prepaid rental gives its unused days back as money; a club title
     * has not been charged yet, so returning it settles the days actually read and stops the
     * meter — which is the only way "read it for three days" can cost three days.
     */
    public function cancel(EBookRental $rental, User $actor, ?string $reason = null): EBookRental
    {
        if ($rental->user_id !== $actor->id) {
            abort(404);
        }

        if ($rental->status !== EBookRental::STATUS_ACTIVE) {
            return $rental;
        }

        $plan = $rental->plan ?? $this->defaultPlan();
        [$settlement, $heldDays] = $plan->isClub()
            ? $this->clubCharge($rental, max(1, $plan->periodDays()))
            : [0, 0];
        $refund = $plan->isClub() ? 0 : (config('atutu.ebooks.rental.refund_partial', true) ? $rental->refundAmount() : 0);

        DB::transaction(function () use ($rental, $actor, $plan, $heldDays, $settlement, $refund, $reason): void {
            $locked = EBookRental::query()->lockForUpdate()->findOrFail($rental->getKey());
            $billedBefore = (int) $locked->amount_billed;

            if ($settlement > 0) {
                $this->wallets->debit(
                    $actor,
                    $settlement,
                    WalletTransaction::REASON_PURCHASE,
                    $locked,
                    'Borrowing '.$heldDays.' days of '.$locked->product?->name,
                    [
                        'purpose' => 'ebook_rental_settle',
                        'rental_id' => (int) $locked->id,
                        'product_id' => (int) $locked->product_id,
                        'days' => $heldDays,
                        'daily_rate' => round((float) $plan->daily_rate, 2),
                    ],
                );

                $this->earnings->credit($locked, $settlement, 'Borrowing earning for '.($locked->product?->name ?? 'a borrowed title'), [
                    'cycle' => 'settlement',
                    'days' => $heldDays,
                ]);
            }

            if ($refund > 0) {
                $this->wallets->credit(
                    $actor,
                    $refund,
                    WalletTransaction::REASON_REFUND,
                    $locked,
                    'Unused days returned on '.$locked->product?->name,
                    [
                        'purpose' => 'ebook_rental_refund',
                        'rental_id' => (int) $locked->id,
                        'unused_days' => $locked->unusedDays(),
                    ],
                );

                $reversed = $this->earnings->reverseForRefund($locked, $refund, $billedBefore);

                $this->wallets->reversePlatformFee(
                    $refund - $reversed,
                    $locked,
                    'Platform share reversal: unused days returned on '.($locked->product?->name ?? 'a borrowed title'),
                    [
                        'purpose' => 'ebook_rental_fee_reversal',
                        'rental_id' => (int) $locked->id,
                        'product_id' => (int) $locked->product_id,
                        'refund_amount' => $refund,
                    ],
                );
            }

            $locked->forceFill([
                'status' => EBookRental::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancel_reason' => $reason === null ? null : mb_substr(trim($reason), 0, 200),
                'amount_billed' => $billedBefore + $settlement,
                'refund_amount' => (int) $locked->refund_amount + $refund,
                'last_billed_at' => $settlement > 0 ? now() : $locked->last_billed_at,
            ])->save();
        });

        return $rental->refresh();
    }

    /**
     * The fortnight clock. Called by the scheduler: remind before charging, collect the
     * cycles that came due, and let the ones nobody renewed close on their own.
     *
     * @return array{reminded: int, billed: int, expired: int}
     */
    public function settleDue(int $limit = 60): array
    {
        $remindHours = max(0, (int) config('atutu.ebooks.rental.remind_hours', 48));
        $graceDays = max(0, (int) config('atutu.ebooks.rental.grace_days', 3));

        $reminded = EBookRental::query()
            ->live()
            ->whereNull('reminded_at')
            ->where('next_bill_at', '<=', now()->addHours($remindHours))
            ->where('auto_renew', true)
            ->limit($limit)
            ->get();

        foreach ($reminded as $rental) {
            $this->notifications->notify(
                $rental->user_id,
                'books.rental_due',
                'Borrowing renews '.($rental->ends_at?->diffForHumans() ?? 'shortly'),
                ($rental->product?->name ?? 'A borrowed title').' will be charged again unless you turn renewals off.',
                ['rental_id' => (int) $rental->id, 'product_id' => (int) $rental->product_id],
                'ebook-renewal-'.$rental->id.'-'.$rental->next_bill_at?->getTimestamp(),
            );
            $rental->forceFill(['reminded_at' => now()])->save();
        }

        $billed = 0;

        // Club cycles are collected once for the group, not once per title, so the member
        // sees one fortnight line in their wallet instead of four.
        $clubGroups = EBookRental::query()
            ->live()
            ->whereNotNull('next_bill_at')
            ->where('next_bill_at', '<=', now())
            ->whereHas('plan', fn ($q) => $q->where('kind', EBookRentalPlan::KIND_CLUB))
            ->get()
            ->groupBy(fn (EBookRental $rental): string => implode('|', [(int) $rental->user_id, (int) $rental->next_bill_at?->getTimestamp()]));

        foreach ($clubGroups as $group) {
            if ($this->collectClubCycle($group)) {
                $billed += $group->count();
            }
        }

        $renewed = EBookRental::query()
            ->live()
            ->whereHas('plan', fn ($q) => $q->where('kind', EBookRentalPlan::KIND_PER_TITLE))
            ->whereNotNull('next_bill_at')
            ->where('next_bill_at', '<=', now())
            ->where('auto_renew', true)
            ->limit($limit)
            ->get();

        foreach ($renewed as $rental) {
            $user = $rental->user ?? User::find($rental->user_id);

            if ($user === null) {
                continue;
            }

            try {
                $this->renew($rental, $user);
                $billed++;
            } catch (ValidationException) {
                // No wallet for it. The rental runs out at its own date rather than leaving
                // a member blocked by a renewal they never agreed to fund.
                $rental->forceFill(['auto_renew' => false, 'reminded_at' => now()])->save();
            }
        }

        $expired = EBookRental::query()
            ->overdueEnd($graceDays)
            ->limit($limit)
            ->get()
            ->each(function (EBookRental $rental): void {
                $rental->forceFill(['status' => EBookRental::STATUS_EXPIRED, 'auto_renew' => false])->save();
            })
            ->count();

        return ['reminded' => $reminded->count(), 'billed' => $billed, 'expired' => $expired];
    }

    /**
     * The open borrowing of a title, if the member has one. This is what grants a file URL
     * to someone who has not bought the book.
     */
    public function openRental(User $user, Product $product): ?EBookRental
    {
        return EBookRental::query()
            ->live()
            ->where('user_id', $user->id)
            ->where('product_id', $product->id)
            ->latest('id')
            ->first();
    }

    /**
     * @return Collection<int, EBookRental>
     */
    public function live(User $user): Collection
    {
        return EBookRental::query()
            ->live()
            ->where('user_id', $user->id)
            ->with(['product:id,name,author_name,image_url,pages,language,price,currency', 'plan'])
            ->latest('started_at')
            ->get();
    }

    public function holds(Product $product): int
    {
        return EBookRental::query()->live()->where('product_id', $product->id)->count();
    }

    /**
     * Borrowings that have closed, so a member can see what the fortnight collections were
     * against rather than trusting a wallet line with no title on it.
     *
     * @return Collection<int, EBookRental>
     */
    public function history(User $user, int $limit = 40): Collection
    {
        return EBookRental::query()
            ->where('user_id', $user->id)
            ->where('status', '!=', EBookRental::STATUS_ACTIVE)
            ->with(['product:id,name,author_name,image_url,currency', 'plan'])
            ->latest('id')
            ->limit(max(1, min(100, $limit)))
            ->get();
    }

    /**
     * Where the club cycle stands for this member: the day the next collection runs, what the
     * titles already on the shelf have accrued since the last one, and how many slots are left.
     *
     * @return array<string, mixed>
     */
    public function cycleState(User $user): array
    {
        $club = $this->clubRentals($user);
        $anchor = $this->clubAnchor($user);
        $window = $anchor?->plan?->periodDays() ?? $this->defaultPlan()->periodDays();

        $accrued = $club->reduce(function (int $carry, EBookRental $rental) use ($window): int {
            [$amount] = $this->clubCharge($rental, max(1, $window));

            return $carry + $amount;
        }, 0);

        return [
            'titles' => $club->count(),
            'limit' => $anchor?->plan?->titleLimit() ?? $this->defaultPlan()->titleLimit(),
            'daily_rate' => round((float) ($anchor?->daily_rate ?? $this->defaultPlan()->daily_rate), 2),
            'period_days' => max(1, $window),
            'next_bill_at' => $anchor?->next_bill_at?->toIso8601String(),
            'days_to_collection' => $anchor?->next_bill_at === null
                ? null
                : max(0, (int) ceil(now()->diffInSeconds($anchor->next_bill_at, false) / 86400)),
            'accrued' => $accrued,
            'currency' => config('atutu.ebooks.currency', 'MMK'),
        ];
    }

    private function collectClubCycle(Collection $group): bool
    {
        $first = $group->first();

        if ($first === null) {
            return false;
        }

        $user = $first->user ?? User::find($first->user_id);
        $plan = $first->plan ?? $this->defaultPlan();

        if ($user === null) {
            return false;
        }

        $window = max(1, $plan->periodDays());
        $lines = $group->mapWithKeys(function (EBookRental $rental) use ($window): array {
            [$amount, $days] = $this->clubCharge($rental, $window);

            return [(int) $rental->id => ['amount' => $amount, 'days' => $days]];
        });

        $total = (int) $lines->sum(fn (array $line): int => $line['amount']);

        if ($total > 0) {
            try {
                $rentals = $group->keyBy('id');

                DB::transaction(function () use ($user, $first, $total, $lines, $plan, $window, $rentals): void {
                    $this->wallets->debit(
                        $user,
                        $total,
                        WalletTransaction::REASON_PURCHASE,
                        $first,
                        'eBook borrowing, '.$lines->count().' titles for '.$window.' days',
                        [
                            'purpose' => 'ebook_rental_cycle',
                            'plan_id' => (int) $plan->id,
                            'titles' => $lines->count(),
                            'rental_ids' => $lines->keys()->all(),
                            'daily_rate' => round((float) $plan->daily_rate, 2),
                            'days' => $window,
                        ],
                    );

                    $until = now()->addDays($window);

                    foreach ($lines as $id => $line) {
                        EBookRental::query()->whereKey($id)->update([
                            'amount_billed' => DB::raw('amount_billed + '.max(0, $line['amount'])),
                            'days_billed' => DB::raw('days_billed + '.max(0, $line['days'])),
                            'last_billed_at' => now(),
                            'reminded_at' => null,
                            'ends_at' => $until,
                            'next_bill_at' => $until,
                            'updated_at' => now(),
                        ]);

                        $rental = $rentals->get($id);

                        if ($rental !== null && (int) $line['amount'] > 0) {
                            $this->earnings->credit($rental, (int) $line['amount'], 'Borrowing earning for '.($rental->product?->name ?? 'a borrowed title'), [
                                'cycle' => 'club',
                                'days' => (int) $line['days'],
                            ]);
                        }
                    }
                });
            } catch (ValidationException) {
                // The wallet refused. Turn renewals off and let the window close on schedule,
                // so a failed collection never leaves a debt sitting against an open book.
                $group->each(fn (EBookRental $rental) => $rental->forceFill(['auto_renew' => false, 'reminded_at' => now()])->save());

                return false;
            }

            $this->notifications->notify(
                $user,
                'books.rental_billed',
                'Borrowing billed for another '.$window.' days',
                $lines->count().' titles continue on your shelf.',
                ['rental_ids' => $lines->keys()->all(), 'amount' => $total],
                'ebook-cycle-'.$user->id.'-'.now()->format('YmdH'),
            );

            return true;
        }

        // Nothing owed (a rate of zero, or a title taken and returned inside the window).
        // The shelf still moves forward, because a club period is a promise, not an invoice.
        $until = now()->addDays($window);
        $group->each(fn (EBookRental $rental) => $rental->forceFill([
            'ends_at' => $until,
            'next_bill_at' => $until,
            'reminded_at' => null,
        ])->save());

        return true;
    }

    /**
     * What one club title owes for the window that just closed, and how many days that covers.
     *
     * Measured from the last collection rather than from the borrow date, so a second
     * fortnight does not re-bill the first, and a book taken on day nine of a window is
     * charged for six days rather than fourteen. Half-kyat rates become whole kyats here: the
     * published fortnight (37.5 x 14 = 525) needs no rounding, and the odd mid-window return
     * rounds to the kyat the wallet can actually move.
     *
     * @return array{0: int, 1: int}
     */
    private function clubCharge(EBookRental $rental, int $window): array
    {
        $rate = (float) $rental->daily_rate;

        if ($rate <= 0) {
            return [0, 0];
        }

        $since = $rental->last_billed_at ?? $rental->started_at ?? $rental->created_at ?? now();
        $elapsed = (int) ceil(max(0, (float) $since->diffInSeconds(now(), false)) / 86400);
        $days = max(1, min($window, max(1, $elapsed)));

        return [(int) round($rate * $days), $days];
    }

    private function chargeFor(EBookRentalPlan $plan, int $days): int
    {
        $override = (int) $plan->price;

        if ($override > 0 && $days === $plan->periodDays()) {
            return $override;
        }

        return (int) round((float) $plan->daily_rate * max(1, $days));
    }

    /**
     * @return Collection<int, EBookRental>
     */
    private function clubRentals(User $user): Collection
    {
        return EBookRental::query()
            ->live()
            ->where('user_id', $user->id)
            ->whereHas('plan', fn ($q) => $q->where('kind', EBookRentalPlan::KIND_CLUB))
            ->with('plan')
            ->orderBy('id')
            ->get();
    }

    private function clubAnchor(User $user): ?EBookRental
    {
        return $this->clubRentals($user)->first();
    }

    private function resolvePlan(int|string|null $planId): EBookRentalPlan
    {
        if ($planId === null || $planId === '') {
            return $this->defaultPlan();
        }

        $plan = EBookRentalPlan::query()->active()->find((int) $planId)
            ?? EBookRentalPlan::query()->active()->where('slug', (string) $planId)->first();

        if ($plan === null) {
            throw ValidationException::withMessages(['plan_id' => ['This borrowing plan is no longer open.']]);
        }

        return $plan;
    }

    private function defaultPlan(): EBookRentalPlan
    {
        $plan = EBookRentalPlan::query()->active()->orderBy('position')->orderBy('id')->first();

        if ($plan !== null) {
            return $plan;
        }

        // A deployment that has not seeded plans still has to be able to price a rental, so
        // the published rate becomes an unsaved plan rather than a null check in six places.
        return new EBookRentalPlan([
            'slug' => 'fortnight',
            'name' => 'Fortnight borrowing',
            'kind' => EBookRentalPlan::KIND_PER_TITLE,
            'daily_rate' => (float) config('atutu.ebooks.rental.daily_rate', 37.5),
            'period_days' => (int) config('atutu.ebooks.rental.period_days', 14),
            'title_limit' => 1,
            'currency' => (string) config('atutu.ebooks.currency', 'MMK'),
            'is_active' => true,
        ]);
    }

    private function assertRentable(User $user, Product $product, EBookRentalPlan $plan): void
    {
        if (! $product->isEbook() || ! $product->is_active) {
            throw ValidationException::withMessages(['product' => ['This title cannot be borrowed.']]);
        }

        if (! $product->hasDigitalFile() && ! EBookFile::query()->where('product_id', $product->id)->exists()) {
            throw ValidationException::withMessages(['product' => ['This title has no file to borrow yet.']]);
        }

        if ($product->isFree()) {
            throw ValidationException::withMessages(['product' => ['This title is free — claim it instead of renting it.']]);
        }

        if ($this->access->owns($user, $product)) {
            throw ValidationException::withMessages(['product' => ['You already own this title.']]);
        }

        if ($this->openRental($user, $product) !== null) {
            throw ValidationException::withMessages(['product' => ['This title is already on your borrowed shelf.']]);
        }

        $live = $this->live($user);

        $maxActive = (int) config('atutu.ebooks.rental.max_active', 12);

        if ($live->count() >= $maxActive) {
            throw ValidationException::withMessages([
                'rental' => ['You can borrow up to '.$maxActive.' titles at a time. Return one to make room.'],
            ]);
        }

        if ($plan->isClub() && $this->clubRentals($user)->count() >= $plan->titleLimit()) {
            throw ValidationException::withMessages([
                'plan' => ['This plan covers '.$plan->titleLimit().' titles, and all of them are out.'],
            ]);
        }
    }
}
