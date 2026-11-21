<?php

namespace App\Modules\Shorts\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shorts\Models\Short;
use App\Modules\Shorts\Models\ShortTip;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Validation\ValidationException;

/**
 * The tip jar: a viewer decides a clip was worth paying for.
 *
 * This is the only Shorts money flow that does not depend on the platform having a
 * good month — the fan's wallet funds the creator's wallet in one movement and the
 * platform's cut is taken out of the gross, the same way a ride tip settles. Because
 * the transfer is real double-entry, a creator's earnings panel never shows money
 * that is not sitting in their balance.
 */
final class ShortTips
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly NotificationService $notifications,
        private readonly ShortAccess $access,
        private readonly AuditLogger $audit,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('atutu.shorts.tips_enabled', true);
    }

    /**
     * @return array{min: int, max: int, fee_bps: int, currency: string}
     */
    public static function termsConfig(): array
    {
        $min = max(1, (int) config('atutu.shorts.tip_min', 100));

        return [
            'min' => $min,
            'max' => max($min, (int) config('atutu.shorts.tip_max', 500000)),
            'fee_bps' => max(0, min(5000, (int) config('atutu.shorts.tip_fee_bps', 500))),
            'currency' => (string) config('atutu.wallet.currency', 'ATT'),
        ];
    }

    /**
     * @return array{min: int, max: int, fee_bps: int, currency: string}
     */
    public function terms(): array
    {
        return self::termsConfig();
    }

    /**
     * @param  array{amount: int, message?: ?string, anonymous?: bool}  $data
     */
    public function tip(User $fan, Short $short, array $data): ShortTip
    {
        $short->loadMissing('creator');
        $creator = $short->creator;

        if ($creator === null) {
            abort(404);
        }

        $this->assertVisibleTo($fan, $short);

        if ($creator->is($fan)) {
            throw ValidationException::withMessages([
                'amount' => ['You cannot tip your own clip.'],
            ]);
        }

        $terms = $this->terms();
        $amount = (int) ($data['amount'] ?? 0);

        if ($amount < $terms['min'] || $amount > $terms['max']) {
            throw ValidationException::withMessages([
                'amount' => ['Tips must be between '.number_format($terms['min']).' and '.number_format($terms['max']).'.'],
            ]);
        }

        $fee = intdiv($amount * $terms['fee_bps'], 10000);
        $net = max(1, $amount - $fee);

        [$out, $in] = $this->wallets->transferBetween(
            $fan,
            $creator,
            $net,
            WalletTransaction::REASON_SHORT_TIP_OUT,
            WalletTransaction::REASON_SHORT_TIP_IN,
            $short,
            'Tip to '.$creator->displayName(),
            'Fan tip',
            ['creator_id' => $creator->id, 'gross' => $amount, 'fee' => $fee],
            ['fan_id' => $fan->id, 'gross' => $amount, 'fee' => $fee],
            $fee,
        );

        $tip = ShortTip::query()->create([
            'short_id' => $short->id,
            'creator_id' => $creator->id,
            'fan_id' => $fan->id,
            'amount' => $amount,
            'fee' => $fee,
            'net_amount' => $net,
            'currency' => $terms['currency'],
            'message' => $this->message($data['message'] ?? null),
            'anonymous' => (bool) ($data['anonymous'] ?? false),
            'out_transaction_id' => $out->id,
            'in_transaction_id' => $in->id,
        ]);

        $this->audit->log('short.tipped', $fan, $short, [
            'tip_id' => $tip->id,
            'amount' => $amount,
            'net' => $net,
            'fee' => $fee,
        ]);

        $this->notify($tip, $fan, $creator, $short);

        return $tip;
    }

    /**
     * The receipts behind a creator's tip total, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function receivedBy(User $creator, int $limit = 20): array
    {
        return ShortTip::query()
            ->forCreator($creator)
            ->with(['fan:id,name,username', 'short:id,caption'])
            ->latest('id')
            ->limit(max(1, min(100, $limit)))
            ->get()
            ->map(fn (ShortTip $tip): array => [
                'id' => (int) $tip->id,
                'short_id' => $tip->short_id === null ? null : (int) $tip->short_id,
                'caption' => $tip->short?->caption,
                'from' => $tip->anonymous ? null : $tip->fan?->name,
                'anonymous' => $tip->anonymous,
                'amount' => (int) $tip->net_amount,
                'fee' => (int) $tip->fee,
                'gross' => (int) $tip->amount,
                'message' => $tip->message,
                'currency' => $tip->currency,
                'at' => $tip->created_at?->toIso8601String(),
            ])
            ->all();
    }

    private function assertVisibleTo(User $fan, Short $short): void
    {
        if (! self::enabled()) {
            abort(404, 'Tips are not enabled on this install.');
        }

        $this->access->assertVisible($short, $fan);
    }

    private function message(?string $raw): ?string
    {
        $raw = trim((string) $raw);

        return $raw === '' ? null : mb_substr($raw, 0, 255);
    }

    private function notify(ShortTip $tip, User $fan, User $creator, Short $short): void
    {
        try {
            $this->notifications->notify(
                $creator,
                'short.tip',
                'You received a tip',
                ($tip->anonymous ? 'A viewer' : $fan->displayName())
                    .' tipped you '
                    .Money::format((int) $tip->net_amount, $tip->currency)
                    .' on a clip'
                    .($tip->message !== null ? ': "'.$tip->message.'"' : '.'),
                [
                    'short_id' => (int) $short->id,
                    'tip_id' => (int) $tip->id,
                    'amount' => (int) $tip->net_amount,
                ],
            );
        } catch (\Throwable $exception) {
            report($exception);
        }
    }
}
