<?php

namespace App\Modules\Mate\Support;

use App\Modules\Mate\Models\MateProfile;
use App\Modules\Mate\Models\MateWallet;
use App\Modules\Mate\Models\MateWalletEntry;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Diamonds: in through the wallet, out through Mate, never back.
 *
 * Every movement is one row in `mate_wallet_entries` written inside the same transaction as the
 * balance it describes, and the balance is read under a row lock. That is the whole design — a
 * social currency is the first place a race shows up, and it shows up as a member holding more
 * gifts than they paid for.
 *
 * Buying is the only point where the two money systems touch. ATT leaves the real wallet with its
 * own reason code, diamonds appear here, and there is deliberately no reverse direction: a gift
 * that could be withdrawn would make every room a money market.
 */
final class MateDiamonds
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly MateAccess $access,
    ) {}

    /**
     * @return array<string, array{att: int, diamonds: int, bonus: int}>
     */
    public static function packs(): array
    {
        $packs = (array) config('atutu.mate.diamond_packs', []);

        return array_map(static fn (array $pack): array => [
            'att' => max(1, (int) ($pack['att'] ?? 0)),
            'diamonds' => max(1, (int) ($pack['diamonds'] ?? 0)),
            'bonus' => max(0, (int) ($pack['bonus'] ?? 0)),
        ], $packs);
    }

    /**
     * @return array<string, mixed>
     */
    public function balance(User $user): array
    {
        $wallet = MateWallet::forUser($user->id);

        return [
            'diamonds' => (int) $wallet->diamonds,
            'lifetime_earned' => (int) $wallet->lifetime_earned,
            'lifetime_spent' => (int) $wallet->lifetime_spent,
            'daily_available' => $this->dailyGrantReady($wallet),
            'packs' => self::packs(),
        ];
    }

    /**
     * Buy diamonds with the ATT already sitting in the member's wallet.
     *
     * @return array{diamonds: int, balance: int, att_spent: int}
     */
    public function buy(User $user, string $packCode): array
    {
        $this->access->assertAvailable();
        $packs = self::packs();

        if (! isset($packs[$packCode])) {
            throw ValidationException::withMessages(['pack' => ['No such bundle of diamonds.']]);
        }

        $pack = $packs[$packCode];
        $total = $pack['diamonds'] + $pack['bonus'];

        return DB::transaction(function () use ($user, $pack, $total, $packCode): array {
            // The ATT debit is the outer fact: if it fails there is no diamond to reconcile.
            $this->wallets->debit(
                $user,
                $pack['att'],
                WalletTransaction::REASON_MATE_DIAMONDS,
                null,
                'Mate diamonds ('.$packCode.')',
                ['pack' => $packCode, 'diamonds' => $total],
            );

            $entry = $this->credit($user->id, $total, MateWalletEntry::REASON_PURCHASE, 'Bought with ATT');

            return ['diamonds' => $total, 'balance' => (int) $entry->balance_after, 'att_spent' => $pack['att']];
        });
    }

    /**
     * The free daily handful, once per calendar day.
     *
     * @return array{diamonds: int, balance: int}|null null when already claimed today
     */
    public function dailyGrant(User $user): ?array
    {
        $this->access->assertAvailable();
        $wallet = MateWallet::lockForUser($user->id);

        if (! $this->dailyGrantReady($wallet)) {
            return null;
        }

        $amount = max(0, (int) config('atutu.mate.daily_diamonds', 5));

        if ($amount === 0) {
            return null;
        }

        $entry = $this->record($wallet, $amount, MateWalletEntry::REASON_DAILY_GRANT, 'Daily check-in');
        $wallet->forceFill(['daily_grant_at' => now()])->save();

        return ['diamonds' => $amount, 'balance' => (int) $entry->balance_after];
    }

    /**
     * Take diamonds out. Throws when the member cannot cover the spend.
     */
    public function spend(User $user, int $amount, string $reason, string $note, ?Model $reference = null): MateWalletEntry
    {
        $this->access->assertAvailable();
        $amount = max(1, $amount);

        return DB::transaction(function () use ($user, $amount, $reason, $note, $reference): MateWalletEntry {
            $wallet = MateWallet::lockForUser($user->id);

            if ((int) $wallet->diamonds < $amount) {
                throw ValidationException::withMessages([
                    'diamonds' => ['This costs '.number_format($amount)
                        .' diamonds and you have '.number_format((int) $wallet->diamonds).'.'],
                ]);
            }

            return $this->record($wallet, -$amount, $reason, $note, $reference);
        });
    }

    /**
     * Diamonds landing on someone who was gifted.
     */
    public function award(int $userId, int $amount, string $reason, string $note, ?Model $reference = null): MateWalletEntry
    {
        return $this->record(
            MateWallet::lockForUser($userId),
            max(1, $amount),
            $reason,
            $note,
            $reference,
        );
    }

    /**
     * Buy VIP days with diamonds — the visible half of the membership.
     *
     * @return array{days: int, expires_at: string, balance: int}
     */
    public function buyVip(User $user, int $days): array
    {
        $this->access->assertAvailable();
        $days = max(1, min(365, $days));
        $price = $days * max(1, (int) config('atutu.mate.vip_diamonds_per_day', 30));
        $profile = MateProfile::forUser($user->id);
        $entry = $this->spend(
            $user,
            $price,
            MateWalletEntry::REASON_VIP,
            'VIP for '.$days.($days === 1 ? ' day' : ' days'),
        );

        // Bought from the later of now or the existing expiry, so a member with nine days left
        // gets nine plus ten rather than a flat ten.
        $base = $profile->vip_expires_at !== null && $profile->vip_expires_at->isFuture()
            ? $profile->vip_expires_at->copy()
            : now();

        $profile->forceFill(['vip_expires_at' => $base->addDays($days)])->save();

        return [
            'days' => $days,
            'expires_at' => $profile->vip_expires_at->toIso8601String(),
            'balance' => (int) $entry->balance_after,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function statement(User $user, int $limit = 30): array
    {
        return MateWalletEntry::query()
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->limit(max(1, min(100, $limit)))
            ->get()
            ->map(fn (MateWalletEntry $entry): array => [
                'id' => (int) $entry->id,
                'amount' => (int) $entry->amount,
                'balance' => (int) $entry->balance_after,
                'reason' => $entry->reason,
                'note' => $entry->note,
                'at' => $entry->created_at?->toIso8601String(),
            ])
            ->all();
    }

    private function credit(int $userId, int $amount, string $reason, string $note): MateWalletEntry
    {
        return $this->record(MateWallet::lockForUser($userId), $amount, $reason, $note);
    }

    private function record(
        MateWallet $wallet,
        int $amount,
        string $reason,
        ?string $note = null,
        ?Model $reference = null,
    ): MateWalletEntry {
        $balance = max(0, (int) $wallet->diamonds + $amount);
        $wallet->diamonds = $balance;

        if ($amount > 0) {
            $wallet->lifetime_earned = (int) $wallet->lifetime_earned + $amount;
        } else {
            $wallet->lifetime_spent = (int) $wallet->lifetime_spent - $amount;
        }

        $wallet->save();

        return MateWalletEntry::query()->create([
            'wallet_id' => $wallet->id,
            'user_id' => $wallet->user_id,
            'amount' => $amount,
            'balance_after' => $balance,
            'reason' => $reason,
            'note' => $note === null ? null : mb_substr($note, 0, 191),
            'reference_type' => $reference?->getMorphClass(),
            'reference_id' => $reference?->getKey(),
        ]);
    }

    private function dailyGrantReady(MateWallet $wallet): bool
    {
        return $wallet->daily_grant_at === null || $wallet->daily_grant_at->lt(now()->startOfDay());
    }
}
