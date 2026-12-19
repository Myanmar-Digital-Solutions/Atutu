<?php

namespace App\Modules\EBooks\Services;

use App\Modules\EBooks\Models\EBookRental;
use App\Modules\EBooks\Models\EBookRentalEarning;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductRoyaltySplit;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Support\Facades\Log;

/**
 * The creator's side of a collected rental charge.
 *
 * A borrow is split the same way a sale is: `atutu.ebooks.rental.author_share_bps`
 * (70% by default) of the money collected goes to the title's royalty credits, with
 * the remainder of that pool going to the seller. A contributor book with no credits
 * pays its contributor the whole pool, and the rest of the charge is booked as
 * platform revenue. Returning early reverses the earned rows in the same proportion
 * as the unused days refunded, and reverses the matching platform fee, so the shop
 * clearing account comes back to zero.
 */
class EBookEarningService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly NotificationService $notifications,
    ) {}

    public function authorShareBps(): int
    {
        return max(0, min(10000, (int) config('atutu.ebooks.rental.author_share_bps', 7000)));
    }

    /**
     * Credit every recipient for one collected charge and book the platform's leftover.
     *
     * @param  array<string, mixed>  $metadata
     * @return int Total credited to creators
     */
    public function credit(EBookRental $rental, int $amount, string $description, array $metadata = []): int
    {
        if ($amount <= 0) {
            return 0;
        }

        $product = $rental->product;

        if ($product === null) {
            return 0;
        }

        $pool = intdiv($amount * $this->authorShareBps(), 10000);
        $credited = 0;

        if ($pool > 0) {
            foreach ($this->sharesFor($product, $pool) as $share) {
                $user = User::query()->find($share['user_id']);

                if ($user === null) {
                    continue;
                }

                try {
                    $transaction = $this->wallets->credit(
                        $user,
                        $share['amount'],
                        WalletTransaction::REASON_EBOOK_RENTAL_EARNING,
                        $rental,
                        $description,
                        $metadata + [
                            'purpose' => 'ebook_rental_earning',
                            'rental_id' => (int) $rental->id,
                            'product_id' => (int) $product->id,
                            'role' => $share['role'],
                            'share_bps' => $share['share_bps'],
                            'gross_amount' => $amount,
                        ],
                    );

                    EBookRentalEarning::query()->create([
                        'rental_id' => $rental->id,
                        'user_id' => $user->id,
                        'role' => $share['role'],
                        'share_bps' => $share['share_bps'],
                        'amount' => $share['amount'],
                        'reversed_amount' => 0,
                        'wallet_transaction_id' => $transaction->id,
                    ]);

                    $credited += $share['amount'];

                    $this->notifications->notify(
                        $user,
                        'books.rental_earning',
                        'Borrowing earning',
                        'We added '.$share['amount'].' to your wallet for '.$product->name.'.',
                        [
                            'rental_id' => (int) $rental->id,
                            'product_id' => (int) $product->id,
                            'amount' => $share['amount'],
                        ],
                        'ebook-earning-'.$transaction->id,
                    );
                } catch (\Throwable $exception) {
                    Log::warning('eBook rental earning credit failed.', [
                        'rental_id' => $rental->id,
                        'user_id' => $user->id,
                        'error' => $exception->getMessage(),
                    ]);
                }
            }
        }

        $platform = $amount - $credited;

        if ($platform > 0) {
            try {
                $this->wallets->recordPlatformFee(
                    $platform,
                    $rental,
                    'Platform share: '.$description,
                    $metadata + [
                        'purpose' => 'ebook_rental_fee',
                        'rental_id' => (int) $rental->id,
                        'product_id' => (int) $product->id,
                    ],
                );
            } catch (\Throwable $exception) {
                Log::warning('eBook rental platform fee posting failed.', [
                    'rental_id' => $rental->id,
                    'amount' => $platform,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        return $credited;
    }

    /**
     * Claw back the creator share of a refunded charge, keeping each recipient's
     * proportion of the original credit. Returns the total reversed so the caller can
     * reverse the platform fee for the rest of the refund.
     */
    public function reverseForRefund(EBookRental $rental, int $refund, int $billed): int
    {
        if ($refund <= 0 || $billed <= 0) {
            return 0;
        }

        $reversed = 0;

        $rows = EBookRentalEarning::query()
            ->where('rental_id', $rental->id)
            ->orderBy('id')
            ->get();

        foreach ($rows as $row) {
            $remaining = (int) $row->amount - (int) $row->reversed_amount;

            if ($remaining <= 0) {
                continue;
            }

            $amount = min($remaining, intdiv((int) $row->amount * $refund, $billed));

            if ($amount <= 0) {
                continue;
            }

            $user = User::query()->find($row->user_id);

            if ($user === null) {
                continue;
            }

            try {
                $transaction = $this->wallets->debit(
                    $user,
                    $amount,
                    WalletTransaction::REASON_EBOOK_RENTAL_REVERSAL,
                    $rental,
                    'Refund adjustment for '.($rental->product?->name ?? 'a borrowed title'),
                    [
                        'purpose' => 'ebook_rental_reversal',
                        'rental_id' => (int) $rental->id,
                        'product_id' => (int) $rental->product_id,
                        'role' => $row->role,
                        'refund_amount' => $refund,
                        'billed_amount' => $billed,
                    ],
                    allowNegative: true,
                );

                $row->forceFill([
                    'reversed_amount' => (int) $row->reversed_amount + $amount,
                    'reversal_transaction_id' => $transaction->id,
                ])->save();

                $reversed += $amount;
            } catch (\Throwable $exception) {
                Log::warning('eBook rental earning reversal failed.', [
                    'rental_id' => $rental->id,
                    'earning_id' => $row->id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        return $reversed;
    }

    /**
     * Split the creator pool across the title's royalty credits, then the seller.
     *
     * @return list<array{user_id: int, role: string, share_bps: int, amount: int}>
     */
    private function sharesFor(Product $product, int $pool): array
    {
        if ($pool <= 0) {
            return [];
        }

        $splits = $product->royaltySplits()->with('publisher:id,user_id')->get();
        $remaining = $pool;
        $splitBps = 0;
        $rows = [];

        foreach ($splits as $split) {
            $userId = $split->recipientUserId();
            $bps = max(0, (int) $split->share_bps);
            $splitBps += $bps;

            if ($userId === null || $bps <= 0 || $remaining <= 0) {
                continue;
            }

            $amount = min($remaining, intdiv($pool * $bps, 10000));

            if ($amount <= 0) {
                continue;
            }

            $rows[] = [
                'user_id' => (int) $userId,
                'role' => (string) $split->role,
                'share_bps' => $bps,
                'amount' => $amount,
            ];
            $remaining -= $amount;
        }

        if ($remaining <= 0) {
            return $rows;
        }

        $sellerId = $product->vendor?->user_id;

        if ($sellerId !== null) {
            $rows[] = [
                'user_id' => (int) $sellerId,
                'role' => 'seller',
                'share_bps' => max(0, 10000 - $splitBps),
                'amount' => $remaining,
            ];
        } elseif ($rows === [] && $product->contributor_id !== null) {
            $rows[] = [
                'user_id' => (int) $product->contributor_id,
                'role' => ProductRoyaltySplit::ROLE_AUTHOR,
                'share_bps' => 10000,
                'amount' => $remaining,
            ];
        }

        return $rows;
    }
}
