<?php

namespace App\Modules\Shop\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Shop\Models\MusicTip;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MusicTipService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * @param  array{amount: int, message?: ?string, anonymous?: bool, product_id?: ?int}  $data
     */
    public function tip(User $fan, Vendor $artist, array $data): MusicTip
    {
        if (! $artist->isActive()) {
            abort(404);
        }

        $artistUser = $artist->user;

        if ($artistUser === null) {
            abort(404);
        }

        if ($artistUser->is($fan)) {
            throw ValidationException::withMessages([
                'amount' => ['You cannot tip yourself.'],
            ]);
        }

        $amount = (int) ($data['amount'] ?? 0);
        $min = max(0, (int) config('atutu.music.tip_min_amount', 500));
        $max = max($min, (int) config('atutu.music.tip_max_amount', 500000));

        if ($amount < $min || $amount > $max) {
            throw ValidationException::withMessages([
                'amount' => ['Tips must be between '.number_format($min).' and '.number_format($max).'.'],
            ]);
        }

        $product = null;

        if (! empty($data['product_id'])) {
            $product = Product::query()
                ->whereKey((int) $data['product_id'])
                ->where('vendor_id', $artist->id)
                ->where('product_type', Product::TYPE_MUSIC)
                ->first();

            if ($product === null) {
                throw ValidationException::withMessages([
                    'product_id' => ['That track does not belong to this artist.'],
                ]);
            }
        }

        $feePercent = max(0, min(100, (int) config('atutu.music.tip_fee_percent', 5)));
        $fee = $feePercent === 0 ? 0 : intdiv($amount * $feePercent, 100);
        $net = max(0, $amount - $fee);
        $currency = (string) config('atutu.shop.currency', 'MMK');

        [$out, $in] = $this->wallets->transferBetween(
            $fan,
            $artistUser,
            $net,
            WalletTransaction::REASON_MUSIC_TIP_OUT,
            WalletTransaction::REASON_MUSIC_TIP_IN,
            $product,
            'Tip to '.$artist->name,
            'Fan tip',
            ['artist_id' => $artist->id, 'gross' => $amount, 'fee' => $fee],
            ['artist_id' => $artist->id, 'gross' => $amount, 'fee' => $fee],
            $fee,
        );

        $anonymous = (bool) ($data['anonymous'] ?? false);

        $tip = DB::transaction(fn (): MusicTip => MusicTip::query()->create([
            'vendor_id' => $artist->id,
            'user_id' => $fan->id,
            'product_id' => $product?->id,
            'amount' => $amount,
            'fee' => $fee,
            'net_amount' => $net,
            'currency' => $currency,
            'message' => $data['message'] ?? null,
            'anonymous' => $anonymous,
            'out_transaction_id' => $out->id,
            'in_transaction_id' => $in->id,
        ]));

        try {
            $this->notifications->notify(
                $artistUser,
                'music.tip',
                'You received a tip',
                ($anonymous ? 'A fan' : $fan->name)
                    .' tipped you '.Money::format($net, $currency)
                    .($tip->message !== null && trim($tip->message) !== '' ? ' and said: "'.trim($tip->message).'"' : '.'),
                [
                    'tip_id' => $tip->id,
                    'product_id' => $tip->product_id,
                    'amount' => $tip->net_amount,
                ],
            );
        } catch (\Throwable $exception) {
            report($exception);
        }

        return $tip;
    }
}
