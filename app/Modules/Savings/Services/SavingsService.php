<?php

namespace App\Modules\Savings\Services;

use App\Modules\Savings\Models\SavingsAccount;
use App\Modules\Savings\Models\SavingsPlan;
use App\Modules\Savings\Models\SavingsTransaction;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SavingsService
{
    public function __construct(private readonly WalletService $wallets) {}

    /**
     * @return Collection<int, SavingsPlan>
     */
    public function plans(): Collection
    {
        return SavingsPlan::query()
            ->active()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /**
     * Bring every account up to date, then summarize the user's savings.
     *
     * @return array{
     *     currency: string,
     *     total_principal: int,
     *     total_interest: int,
     *     total_balance: int,
     *     active_count: int,
     *     accounts: Collection<int, SavingsAccount>
     * }
     */
    public function summary(User $user): array
    {
        $accounts = SavingsAccount::query()
            ->where('user_id', $user->id)
            ->with('plan')
            ->latest('id')
            ->get();

        foreach ($accounts as $account) {
            $this->refresh($account);
        }

        $open = $accounts->whereIn('status', [
            SavingsAccount::STATUS_ACTIVE,
            SavingsAccount::STATUS_MATURED,
        ]);

        return [
            'currency' => (string) config('atutu.wallet.currency', 'ATT'),
            'total_principal' => (int) $open->sum('principal'),
            'total_interest' => (int) $open->sum('interest_accrued'),
            'total_balance' => (int) $open->sum(fn (SavingsAccount $account) => $account->balance()),
            'active_count' => $open->count(),
            'accounts' => $accounts,
        ];
    }

    /**
     * @return Collection<int, SavingsAccount>
     */
    public function accounts(User $user): Collection
    {
        return SavingsAccount::query()
            ->where('user_id', $user->id)
            ->with('plan')
            ->latest('id')
            ->get()
            ->each(fn (SavingsAccount $account) => $this->refresh($account));
    }

    public function open(
        User $user,
        SavingsPlan $plan,
        int $amount,
        ?string $name = null,
    ): SavingsAccount {
        if (! $plan->is_active) {
            throw ValidationException::withMessages([
                'plan_id' => ['This savings plan is not available.'],
            ]);
        }

        $this->assertAmountWithinPlan($plan, $amount);

        return DB::transaction(function () use ($user, $plan, $amount, $name): SavingsAccount {
            $now = now();

            $account = SavingsAccount::query()->create([
                'number' => $this->number(),
                'user_id' => $user->id,
                'savings_plan_id' => $plan->id,
                'name' => $name !== null && trim($name) !== '' ? trim($name) : $plan->name,
                'status' => SavingsAccount::STATUS_ACTIVE,
                'principal' => $amount,
                'interest_accrued' => 0,
                'interest_paid' => 0,
                'total_deposited' => $amount,
                'interest_remainder' => 0,
                'interest_basis' => $plan->interest_basis,
                'interest_bps' => $plan->interest_bps,
                'term_days' => $plan->term_days,
                'currency' => $plan->currency,
                'opened_at' => $now,
                'maturity_at' => $plan->isFlexi()
                    ? null
                    : $now->copy()->addDays($plan->term_days),
                'last_accrued_at' => $now,
            ]);

            $this->wallets->debit(
                $user,
                $amount,
                WalletTransaction::REASON_SAVINGS_DEPOSIT,
                $account,
                'Opened '.$account->name,
                ['savings_account_id' => $account->id, 'savings_number' => $account->number],
            );

            $account->transactions()->create([
                'user_id' => $user->id,
                'type' => SavingsTransaction::TYPE_DEPOSIT,
                'amount' => $amount,
                'balance_after' => $account->balance(),
                'description' => 'Opening deposit',
            ]);

            return $account->fresh(['plan']);
        });
    }

    public function deposit(User $user, SavingsAccount $account, int $amount): SavingsAccount
    {
        if (! $account->isFlexi()) {
            throw ValidationException::withMessages([
                'amount' => ['Locked savings cannot be topped up. Open a new savings account instead.'],
            ]);
        }

        $this->refresh($account);

        return DB::transaction(function () use ($user, $account, $amount): SavingsAccount {
            /** @var SavingsAccount $locked */
            $locked = SavingsAccount::query()->lockForUpdate()->findOrFail($account->id);

            if (! $locked->isActive()) {
                throw ValidationException::withMessages([
                    'account' => ['This savings account is no longer active.'],
                ]);
            }

            if ($amount < 1) {
                throw ValidationException::withMessages([
                    'amount' => ['The amount must be greater than zero.'],
                ]);
            }

            if ($amount < (int) $locked->plan->min_amount) {
                throw ValidationException::withMessages([
                    'amount' => ['The minimum deposit is '.(int) $locked->plan->min_amount.'.'],
                ]);
            }

            $maximum = $locked->plan->max_amount;
            if ($maximum !== null && $locked->principal + $amount > (int) $maximum) {
                throw ValidationException::withMessages([
                    'amount' => ['This account cannot exceed '.$maximum.' '.$locked->currency.'.'],
                ]);
            }

            $this->wallets->debit(
                $user,
                $amount,
                WalletTransaction::REASON_SAVINGS_DEPOSIT,
                $locked,
                'Deposit to '.$locked->name,
                ['savings_account_id' => $locked->id, 'savings_number' => $locked->number],
            );

            $locked->forceFill([
                'principal' => $locked->principal + $amount,
                'total_deposited' => $locked->total_deposited + $amount,
                'last_accrued_at' => $locked->last_accrued_at ?? now(),
            ])->save();

            $locked->transactions()->create([
                'user_id' => $user->id,
                'type' => SavingsTransaction::TYPE_DEPOSIT,
                'amount' => $amount,
                'balance_after' => $locked->balance(),
                'description' => 'Savings deposit',
            ]);

            return $locked->fresh(['plan']);
        });
    }

    /**
     * Withdraw all or part of an account. Locked plans pay out in full only.
     *
     * @return array{account: SavingsAccount, interest_paid: int, principal_paid: int}
     */
    public function withdraw(User $user, SavingsAccount $account, ?int $amount = null): array
    {
        $this->refresh($account);

        return DB::transaction(function () use ($user, $account, $amount): array {
            /** @var SavingsAccount $locked */
            $locked = SavingsAccount::query()->lockForUpdate()->findOrFail($account->id);

            if ($locked->isClosed()) {
                throw ValidationException::withMessages([
                    'account' => ['This savings account is already closed.'],
                ]);
            }

            if (! $locked->isFlexi()) {
                if ($locked->isActive() && $locked->maturity_at !== null && $locked->maturity_at->lte(now())) {
                    $this->matureLocked($locked);
                }

                if (! $locked->isMatured()) {
                    $date = optional($locked->maturity_at)->format('M j, Y');

                    throw ValidationException::withMessages([
                        'account' => ["This savings is locked until {$date}. Early withdrawal is not available."],
                    ]);
                }
            }

            $balance = $locked->balance();
            $amount ??= $balance;

            if ($amount < 1 || $amount > $balance) {
                throw ValidationException::withMessages([
                    'amount' => ['Enter an amount up to '.$balance.' '.$locked->currency.'.'],
                ]);
            }

            if (! $locked->isFlexi() && $amount !== $balance) {
                throw ValidationException::withMessages([
                    'amount' => ['Matured locked savings must be withdrawn in full.'],
                ]);
            }

            $interestPortion = min($amount, (int) $locked->interest_accrued);
            $principalPortion = $amount - $interestPortion;
            $metadata = ['savings_account_id' => $locked->id, 'savings_number' => $locked->number];

            if ($interestPortion > 0) {
                $this->wallets->credit(
                    $user,
                    $interestPortion,
                    WalletTransaction::REASON_SAVINGS_INTEREST,
                    $locked,
                    'Savings interest from '.$locked->name,
                    $metadata,
                );
            }

            if ($principalPortion > 0) {
                $this->wallets->credit(
                    $user,
                    $principalPortion,
                    WalletTransaction::REASON_SAVINGS_WITHDRAWAL,
                    $locked,
                    'Savings withdrawal from '.$locked->name,
                    $metadata,
                );
            }

            $principalAfter = $locked->principal - $principalPortion;
            $interestAfter = $locked->interest_accrued - $interestPortion;

            $locked->forceFill([
                'principal' => $principalAfter,
                'interest_accrued' => $interestAfter,
                'interest_paid' => $locked->interest_paid + $interestPortion,
                'status' => $principalAfter + $interestAfter === 0
                    ? SavingsAccount::STATUS_CLOSED
                    : $locked->status,
                'closed_at' => $principalAfter + $interestAfter === 0 ? now() : null,
            ])->save();

            $locked->transactions()->create([
                'user_id' => $user->id,
                'type' => SavingsTransaction::TYPE_WITHDRAWAL,
                'amount' => $amount,
                'balance_after' => $locked->balance(),
                'description' => $principalAfter + $interestAfter === 0
                    ? 'Closed savings account'
                    : 'Savings withdrawal',
                'metadata' => $interestPortion > 0 ? ['interest_paid' => $interestPortion] : null,
            ]);

            return [
                'account' => $locked->fresh(['plan']),
                'interest_paid' => $interestPortion,
                'principal_paid' => $principalPortion,
            ];
        });
    }

    /**
     * Accrue or mature an account so reads always show the latest balance.
     */
    public function refresh(SavingsAccount $account): void
    {
        if ($account->isClosed()) {
            return;
        }

        if ($account->isFlexi()) {
            if ($account->isActive()) {
                $this->accrueFlexi($account);
            }

            return;
        }

        if (
            $account->isActive()
            && $account->maturity_at !== null
            && $account->maturity_at->lte(now())
        ) {
            DB::transaction(function () use ($account): void {
                /** @var SavingsAccount $locked */
                $locked = SavingsAccount::query()->lockForUpdate()->findOrFail($account->id);

                if ($locked->isActive() && $locked->maturity_at !== null && $locked->maturity_at->lte(now())) {
                    $this->matureLocked($locked);
                }
            });

            $account->refresh();
        }
    }

    /**
     * Process due interest for every open account (scheduled command).
     *
     * @return array{accrued: int, matured: int}
     */
    public function processDue(): array
    {
        $accrued = 0;
        $matured = 0;

        SavingsAccount::query()
            ->where('status', SavingsAccount::STATUS_ACTIVE)
            ->where('interest_basis', SavingsPlan::BASIS_ANNUAL)
            ->chunkById(200, function ($accounts) use (&$accrued): void {
                foreach ($accounts as $account) {
                    if ($this->accrueFlexi($account)) {
                        $accrued++;
                    }
                }
            });

        SavingsAccount::query()
            ->where('status', SavingsAccount::STATUS_ACTIVE)
            ->whereNotNull('maturity_at')
            ->where('maturity_at', '<=', now())
            ->chunkById(200, function ($accounts) use (&$matured): void {
                foreach ($accounts as $account) {
                    DB::transaction(function () use ($account, &$matured): void {
                        /** @var SavingsAccount $locked */
                        $locked = SavingsAccount::query()->lockForUpdate()->findOrFail($account->id);

                        if ($locked->isActive() && $locked->maturity_at !== null && $locked->maturity_at->lte(now())) {
                            $this->matureLocked($locked);
                            $matured++;
                        }
                    });
                }
            });

        return ['accrued' => $accrued, 'matured' => $matured];
    }

    private function accrueFlexi(SavingsAccount $account): bool
    {
        $last = $account->last_accrued_at ?? $account->opened_at;
        if ($last === null) {
            return false;
        }

        $days = (int) $last->diffInDays(now());
        if ($days < 1) {
            return false;
        }

        return DB::transaction(function () use ($account, $days): bool {
            /** @var SavingsAccount $locked */
            $locked = SavingsAccount::query()->lockForUpdate()->findOrFail($account->id);

            if (! $locked->isActive() || ! $locked->isFlexi()) {
                return false;
            }

            $start = $locked->last_accrued_at ?? $locked->opened_at;
            if ($start === null) {
                return false;
            }

            $days = (int) $start->diffInDays(now());
            if ($days < 1) {
                return false;
            }

            $denominator = 10000 * 365;
            $numerator = (int) $locked->principal * (int) $locked->interest_bps * $days
                + (int) $locked->interest_remainder;
            $earned = intdiv($numerator, $denominator);
            $remainder = $numerator % $denominator;

            $locked->forceFill([
                'interest_accrued' => $locked->interest_accrued + $earned,
                'interest_remainder' => $remainder,
                'last_accrued_at' => $start->copy()->addDays($days),
            ])->save();

            if ($earned > 0) {
                $locked->transactions()->create([
                    'user_id' => $locked->user_id,
                    'type' => SavingsTransaction::TYPE_INTEREST,
                    'amount' => $earned,
                    'balance_after' => $locked->balance(),
                    'description' => 'Flexible savings interest ('.$days.' day(s))',
                ]);
            }

            $account->setRawAttributes($locked->getAttributes(), true);

            return $earned > 0;
        });
    }

    private function matureLocked(SavingsAccount $account): void
    {
        $interest = intdiv((int) $account->principal * (int) $account->interest_bps, 10000);

        $account->forceFill([
            'interest_accrued' => $account->interest_accrued + $interest,
            'status' => SavingsAccount::STATUS_MATURED,
            'last_accrued_at' => now(),
        ])->save();

        if ($interest > 0) {
            $account->transactions()->create([
                'user_id' => $account->user_id,
                'type' => SavingsTransaction::TYPE_INTEREST,
                'amount' => $interest,
                'balance_after' => $account->balance(),
                'description' => 'Maturity interest',
            ]);
        }
    }

    private function assertAmountWithinPlan(SavingsPlan $plan, int $amount): void
    {
        if ($amount < (int) $plan->min_amount) {
            throw ValidationException::withMessages([
                'amount' => ['The minimum amount for this plan is '.(int) $plan->min_amount.' '.$plan->currency.'.'],
            ]);
        }

        if ($plan->max_amount !== null && $amount > (int) $plan->max_amount) {
            throw ValidationException::withMessages([
                'amount' => ['The maximum amount for this plan is '.(int) $plan->max_amount.' '.$plan->currency.'.'],
            ]);
        }
    }

    private function number(): string
    {
        return 'SV'.now()->format('ymd').strtoupper(Str::random(10));
    }
}
