<?php

namespace App\Modules\Shop\Services;

use App\Modules\Shop\Models\MusicPlayEvent;
use App\Modules\Shop\Models\MusicRoyaltyEntry;
use App\Modules\Shop\Models\Product;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class MusicRoyaltyService
{
    public function __construct(private readonly WalletService $wallets) {}

    /**
     * Turn an eligible full stream into a royalty entry. Plays are deduplicated
     * per listener, track and day so a looped track cannot drain the budget.
     */
    public function accrue(MusicPlayEvent $event, Product $product): ?MusicRoyaltyEntry
    {
        $rate = max(0, (int) config('atutu.music.royalty_per_play', 5));

        if ($rate <= 0 || ! $event->royalty_eligible || $event->vendor_id === null || $event->user_id === null) {
            return null;
        }

        $alreadyAccrued = MusicRoyaltyEntry::query()
            ->where('product_id', $product->id)
            ->where('user_id', $event->user_id)
            ->where('created_at', '>=', now()->startOfDay())
            ->exists();

        if ($alreadyAccrued) {
            return null;
        }

        $cap = max(0, (int) config('atutu.music.royalty_daily_cap', 10000));
        $earnedToday = (int) MusicRoyaltyEntry::query()
            ->where('vendor_id', $event->vendor_id)
            ->where('created_at', '>=', now()->startOfDay())
            ->sum('amount');

        if ($cap > 0 && $earnedToday + $rate > $cap) {
            return null;
        }

        $entry = MusicRoyaltyEntry::query()->create([
            'vendor_id' => $event->vendor_id,
            'product_id' => $product->id,
            'play_event_id' => $event->id,
            'user_id' => $event->user_id,
            'amount' => $rate,
            'currency' => (string) ($product->currency ?: config('atutu.shop.currency', 'MMK')),
            'status' => MusicRoyaltyEntry::STATUS_PENDING,
        ]);

        $this->payout($entry);

        return $entry->fresh();
    }

    /**
     * Pay a pending entry from the platform revenue ledger. The platform's
     * account is the funding source, so royalties never create new money.
     */
    public function payout(MusicRoyaltyEntry $entry): bool
    {
        if ($entry->status === MusicRoyaltyEntry::STATUS_PAID) {
            return true;
        }

        $entry->loadMissing('vendor.user');

        $artist = $entry->vendor?->user;

        if ($artist === null) {
            return false;
        }

        $platform = $this->wallets->system(WalletService::ACCOUNT_PLATFORM_REVENUE);

        if ((int) $platform->balance < (int) $entry->amount) {
            return false;
        }

        try {
            $transaction = $this->wallets->credit(
                $artist,
                (int) $entry->amount,
                WalletTransaction::REASON_MUSIC_ROYALTY,
                $entry,
                'Music play royalty',
                [
                    'product_id' => $entry->product_id,
                    'play_event_id' => $entry->play_event_id,
                    'vendor_id' => $entry->vendor_id,
                ],
            );

            $entry->forceFill([
                'status' => MusicRoyaltyEntry::STATUS_PAID,
                'paid_at' => now(),
                'wallet_transaction_id' => $transaction->id,
            ])->save();

            return true;
        } catch (\Throwable $exception) {
            Log::warning('Music royalty payout failed.', [
                'entry_id' => $entry->id,
                'error' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Settle backlog entries once platform revenue is available again.
     */
    public function payoutPending(int $limit = 200): int
    {
        $paid = 0;

        MusicRoyaltyEntry::query()
            ->with('vendor.user')
            ->where('status', MusicRoyaltyEntry::STATUS_PENDING)
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->each(function (MusicRoyaltyEntry $entry) use (&$paid): void {
                if ($this->payout($entry)) {
                    $paid++;
                }
            });

        return $paid;
    }

    /**
     * Aggregate royalty totals used by the studio and artist page.
     *
     * @return array{paid: int, pending: int, currency: string}
     */
    public function summary(int $vendorId, ?string $currency = null): array
    {
        $rows = MusicRoyaltyEntry::query()
            ->where('vendor_id', $vendorId)
            ->selectRaw('status, SUM(amount) AS total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return [
            'paid' => (int) ($rows[MusicRoyaltyEntry::STATUS_PAID] ?? 0),
            'pending' => (int) ($rows[MusicRoyaltyEntry::STATUS_PENDING] ?? 0),
            'currency' => (string) ($currency ?: config('atutu.shop.currency', 'MMK')),
        ];
    }
}
