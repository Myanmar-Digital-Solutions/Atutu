<?php

namespace App\Modules\Shop\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\OrderItem;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ResellerEarning;
use App\Modules\Shop\Models\ResellerLink;
use App\Modules\Shop\Models\ResellerProgram;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Reseller commissions: a shop pays a member for sales that member brings.
 *
 * The money is never invented. At checkout the commission is cut out of what
 * the shop would have kept, so the buyer's total, the platform fee and the
 * shop's payout still add up; this service only moves the carved slice and
 * records why. A commission past the monthly cap is held for a person to look
 * at instead of being paid quietly, which is what stops a farm of share links
 * from draining a shop.
 */
class ResellerService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly NotificationService $notifications,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('atutu.shop.reseller.enabled', true);
    }

    public function defaultBps(): int
    {
        return max($this->minBps(), min($this->maxBps(), (int) config('atutu.shop.reseller.default_bps', 1000)));
    }

    public function minBps(): int
    {
        return max(1, (int) config('atutu.shop.reseller.min_bps', 200));
    }

    public function maxBps(): int
    {
        return min(9000, max($this->minBps(), (int) config('atutu.shop.reseller.max_bps', 4000)));
    }

    public function monthlyCap(): int
    {
        return max(0, (int) config('atutu.shop.reseller.monthly_cap', 250000));
    }

    public function requiresApproval(): bool
    {
        return (bool) config('atutu.shop.reseller.require_approval', true);
    }

    public function currency(): string
    {
        return (string) config('atutu.wallet.currency', 'ATT');
    }

    /**
     * A shop putting one of its own products into the reseller catalogue.
     */
    public function open(Vendor $vendor, Product $product, User $actor, int $bps, ?string $pitch = null): ResellerProgram
    {
        $this->assertEnabled();

        if ($product->vendor_id !== $vendor->id) {
            throw ValidationException::withMessages([
                'product_id' => ['This product does not belong to your shop.'],
            ]);
        }

        if (! $product->isOrderable()) {
            throw ValidationException::withMessages([
                'product_id' => ['Only products on sale can be opened to resellers.'],
            ]);
        }

        $program = ResellerProgram::query()->updateOrCreate(
            ['vendor_id' => $vendor->id, 'product_id' => $product->id],
            [
                'created_by' => $actor->id,
                'commission_bps' => $this->assertRate($bps),
                'pitch' => $this->cleanPitch($pitch),
                'status' => $this->requiresApproval() ? ResellerProgram::STATUS_PENDING : ResellerProgram::STATUS_ACTIVE,
            ],
        );

        if (! $program->wasRecentlyCreated) {
            return $program;
        }

        $this->notifications->notify(
            $actor,
            'reseller.program',
            $this->requiresApproval() ? 'Reseller programme submitted' : 'Reseller programme is live',
            $this->requiresApproval()
                ? $product->name.' waits for our ok before resellers can pick it up.'
                : 'Resellers can now share '.$product->name.' for '.self::percent($program->commission_bps).'.',
            ['reseller_program_id' => $program->id],
        );

        return $program;
    }

    /**
     * A new rate is a new promise to the people already selling the product, so
     * it goes back into the queue and tells them.
     */
    public function update(ResellerProgram $program, int $bps, ?string $pitch = null): ResellerProgram
    {
        $this->assertEnabled();

        $rate = $this->assertRate($bps);
        $changed = $rate !== (int) $program->commission_bps;

        $program->forceFill([
            'commission_bps' => $rate,
            'pitch' => $pitch === null ? $program->pitch : $this->cleanPitch($pitch),
            'status' => $changed && $this->requiresApproval() ? ResellerProgram::STATUS_PENDING : $program->status,
            'reviewed_at' => $changed ? null : $program->reviewed_at,
            'review_note' => $changed ? null : $program->review_note,
        ])->save();

        if ($changed) {
            foreach ($program->links()->pluck('user_id') as $userId) {
                $this->notifications->notify(
                    (int) $userId,
                    'reseller.program',
                    'Commission changed on a product you sell',
                    'The shop moved the rate to '.self::percent($rate).'.',
                    ['reseller_program_id' => $program->id],
                );
            }
        }

        return $program->refresh();
    }

    public function close(ResellerProgram $program): ResellerProgram
    {
        $program->forceFill(['status' => ResellerProgram::STATUS_PAUSED])->save();

        return $program;
    }

    public function reopen(ResellerProgram $program): ResellerProgram
    {
        $program->forceFill([
            'status' => $this->requiresApproval() ? ResellerProgram::STATUS_PENDING : ResellerProgram::STATUS_ACTIVE,
        ])->save();

        return $program;
    }

    /**
     * The admin decision on a programme.
     */
    public function review(ResellerProgram $program, bool $approve, User $admin, ?string $note = null): ResellerProgram
    {
        $program->forceFill([
            'status' => $approve ? ResellerProgram::STATUS_ACTIVE : ResellerProgram::STATUS_REJECTED,
            'reviewed_by' => $admin->id,
            'reviewed_at' => now(),
            'review_note' => $this->cleanPitch($note),
        ])->save();

        $recipient = $program->created_by ?? $program->vendor?->user_id;

        if ($recipient !== null) {
            $this->notifications->notify(
                (int) $recipient,
                'reseller.program',
                $approve ? 'Reseller programme approved' : 'Reseller programme not approved',
                $approve
                    ? (string) $program->product?->name.' is in the reseller catalogue at '.self::percent((int) $program->commission_bps).'.'
                    : 'We could not open '.(string) $program->product?->name.' to resellers. '.(string) $program->review_note,
                ['reseller_program_id' => $program->id],
            );
        }

        return $program;
    }

    /**
     * A member takes a link: one per member per product, reused when they return.
     */
    public function join(ResellerProgram $program, User $member, string $channel = ResellerLink::CHANNEL_LINK): ResellerLink
    {
        $this->assertEnabled();

        if (! $program->isActive()) {
            throw ValidationException::withMessages([
                'program' => ['This product is not open to resellers right now.'],
            ]);
        }

        if ($program->vendor?->user_id === $member->id) {
            throw ValidationException::withMessages([
                'program' => ['You cannot earn commission on your own shop.'],
            ]);
        }

        $link = ResellerLink::query()->firstOrNew([
            'reseller_program_id' => $program->id,
            'user_id' => $member->id,
        ]);

        if ($link->exists) {
            if ($link->status !== ResellerLink::STATUS_ACTIVE) {
                $link->forceFill(['status' => ResellerLink::STATUS_ACTIVE])->save();
            }

            return $link;
        }

        $link->channel = in_array($channel, ResellerLink::CHANNELS, true) ? $channel : ResellerLink::CHANNEL_LINK;
        $link->save();

        return $link;
    }

    public function pause(ResellerLink $link): ResellerLink
    {
        $link->forceFill(['status' => ResellerLink::STATUS_PAUSED])->save();

        return $link;
    }

    public function resume(ResellerLink $link): ResellerLink
    {
        $link->forceFill(['status' => ResellerLink::STATUS_ACTIVE])->save();

        return $link;
    }

    public function findByToken(string $token): ?ResellerLink
    {
        $token = trim($token);

        if ($token === '') {
            return null;
        }

        return ResellerLink::query()
            ->with(['program.product', 'program.vendor'])
            ->where('uuid', $token)
            ->first();
    }

    public function recordClick(ResellerLink $link): void
    {
        $link->increment('clicks_count');
        $link->program?->increment('clicks_count');
    }

    /**
     * The link a checkout should honour, or none at all.
     *
     * A bad, stale or self-bought attribution is dropped rather than thrown:
     * nobody loses a purchase because a share token failed to check out.
     */
    public function resolve(?string $token, User $buyer): ?ResellerLink
    {
        if (! $this->enabled() || $token === null || trim($token) === '') {
            return null;
        }

        $link = $this->findByToken($token);
        $program = $link?->program;

        if ($link === null
            || $program === null
            || ! $link->isOpen()
            || $link->user_id === $buyer->id
            || $program->vendor?->user_id === $buyer->id) {
            return null;
        }

        return $link;
    }

    /**
     * What a sold line owes the member who brought it, out of the shop's share.
     */
    public function commissionFor(ResellerLink $link, int $vendorShare): int
    {
        if ($vendorShare <= 0) {
            return 0;
        }

        return $link->program?->commissionOn($vendorShare) ?? 0;
    }

    /**
     * Pay every commission the order owes. Safe to call twice.
     *
     * @return list<ResellerEarning>
     */
    public function creditForOrder(Order $order): array
    {
        if ($order->payment_status !== Order::PAYMENT_PAID
            || in_array($order->status, [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED], true)) {
            return [];
        }

        $items = OrderItem::query()
            ->where('order_id', $order->id)
            ->whereNotNull('reseller_link_id')
            ->where('reseller_amount', '>', 0)
            ->orderBy('id')
            ->get();

        if ($items->isEmpty()) {
            return [];
        }

        $rows = [];

        foreach ($items as $item) {
            if (ResellerEarning::query()->where('order_item_id', $item->id)->exists()) {
                continue;
            }

            $earning = DB::transaction(function () use ($item, $order): ?ResellerEarning {
                $link = ResellerLink::query()->find($item->reseller_link_id);
                $member = $link === null ? null : User::query()->find($link->user_id);

                if ($link === null || $member === null) {
                    return null;
                }

                $row = ResellerEarning::query()->create([
                    'reseller_link_id' => $link->id,
                    'reseller_program_id' => $link->reseller_program_id,
                    'user_id' => $member->id,
                    'vendor_id' => $item->vendor_id,
                    'order_id' => $order->id,
                    'order_item_id' => $item->id,
                    'amount' => (int) $item->reseller_amount,
                    'currency' => (string) $order->currency,
                    'rate_bps' => (int) $item->reseller_bps,
                    'status' => ResellerEarning::STATUS_PENDING,
                ]);

                if ($this->overCap($member, (int) $row->amount)) {
                    $row->forceFill(['hold_note' => 'Monthly reseller cap reached.'])->save();

                    return $row;
                }

                $this->pay($row, $order, $member);

                return $row;
            });

            if ($earning !== null) {
                $rows[] = $earning;
            }
        }

        return $rows;
    }

    /**
     * Take back what was paid, and drop what was never paid, when an order
     * dies. Like the vendor reversal, the debit may go negative: the money was
     * already handed over, and stranding it in the reseller's wallet would
     * leave the ledger worse off than an overdrawn balance.
     */
    public function reverseForOrder(Order $order, string $reason): void
    {
        $rows = ResellerEarning::query()
            ->where('order_id', $order->id)
            ->whereIn('status', [ResellerEarning::STATUS_PENDING, ResellerEarning::STATUS_PAID])
            ->get();

        foreach ($rows as $earning) {
            if (! $earning->isPaid()) {
                $earning->forceFill([
                    'status' => ResellerEarning::STATUS_VOIDED,
                    'hold_note' => $reason,
                ])->save();

                continue;
            }

            $member = $earning->reseller ?? User::query()->find($earning->user_id);

            if ($member === null) {
                continue;
            }

            try {
                $this->wallets->debit(
                    $member,
                    (int) $earning->amount,
                    WalletTransaction::REASON_RESELLER_REVERSAL,
                    $earning,
                    $reason.' for '.$order->number,
                    ['order_id' => $order->id, 'reseller_earning_id' => $earning->id],
                    allowNegative: true,
                );
            } catch (\Throwable $exception) {
                Log::warning('Reseller commission reversal failed.', [
                    'reseller_earning_id' => $earning->id,
                    'error' => $exception->getMessage(),
                ]);

                continue;
            }

            $earning->forceFill([
                'status' => ResellerEarning::STATUS_REVERSED,
                'reversed_at' => now(),
                'hold_note' => $reason,
            ])->save();

            if ($earning->program !== null) {
                $earning->program->forceFill([
                    'sales_count' => max(0, (int) $earning->program->sales_count - 1),
                    'paid_total' => max(0, (int) $earning->program->paid_total - (int) $earning->amount),
                ])->save();
            }

            $earning->link?->decrement('sales_count');

            $this->notifications->notify(
                (int) $earning->user_id,
                'reseller.reversed',
                'Commission taken back',
                Money::format((int) $earning->amount, (string) $earning->currency).' for '.$order->number.' was reversed: '.$reason.'.',
                ['reseller_earning_id' => $earning->id, 'order_id' => $order->id],
            );
        }
    }

    /**
     * Release a held commission once a person has looked at it.
     */
    public function release(ResellerEarning $earning, User $admin): ResellerEarning
    {
        if (! $earning->isHeld()) {
            throw ValidationException::withMessages([
                'earning' => ['Only a held commission can be released.'],
            ]);
        }

        $member = $earning->reseller ?? User::query()->find($earning->user_id);
        $order = $earning->order ?? Order::query()->find($earning->order_id);

        if ($member === null || $order === null) {
            throw ValidationException::withMessages([
                'earning' => ['The member or order behind this commission is gone.'],
            ]);
        }

        // The cap is a queue, not a ceiling: once a person has looked at the
        // payout, paying it is their call, and `released_by` records whose.
        $this->pay($earning, $order, $member, $admin);

        return $earning;
    }

    public function void(ResellerEarning $earning, User $admin, ?string $note = null): ResellerEarning
    {
        if (! $earning->isHeld()) {
            throw ValidationException::withMessages([
                'earning' => ['Only a held commission can be voided.'],
            ]);
        }

        $earning->forceFill([
            'status' => ResellerEarning::STATUS_VOIDED,
            'hold_note' => $this->cleanPitch($note) ?? 'Declined by Atutu.',
        ])->save();

        $this->notifications->notify(
            (int) $earning->user_id,
            'reseller.reversed',
            'Commission not paid',
            (string) $earning->hold_note,
            ['reseller_earning_id' => $earning->id],
        );

        return $earning;
    }

    /**
     * What the member has sold, is owed and is waiting on.
     *
     * @return array<string, mixed>
     */
    public function overview(User $member): array
    {
        $totals = ResellerEarning::query()
            ->where('user_id', $member->id)
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN status = ? AND paid_at >= ? THEN amount ELSE 0 END), 0) as month_paid,'
                .'COALESCE(SUM(CASE WHEN status = ? THEN amount ELSE 0 END), 0) as paid_total,'
                .'COALESCE(SUM(CASE WHEN status = ? THEN amount ELSE 0 END), 0) as held_total,'
                .'COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as held_count',
                [
                    ResellerEarning::STATUS_PAID,
                    now()->startOfMonth()->toDateTimeString(),
                    ResellerEarning::STATUS_PAID,
                    ResellerEarning::STATUS_PENDING,
                    ResellerEarning::STATUS_PENDING,
                ],
            )
            ->first();

        return [
            'currency' => (string) $this->wallets->wallet($member)->currency,
            'cap' => $this->monthlyCap(),
            'active_links' => ResellerLink::query()
                ->where('user_id', $member->id)
                ->where('status', ResellerLink::STATUS_ACTIVE)
                ->count(),
            'links' => ResellerLink::query()
                ->where('user_id', $member->id)
                ->with(['program.product', 'program.vendor'])
                ->latest('id')
                ->get()
                ->map(fn (ResellerLink $link): array => $this->linkRow($link))
                ->all(),
            'earned_month' => (int) ($totals->month_paid ?? 0),
            'earned_total' => (int) ($totals->paid_total ?? 0),
            'held_amount' => (int) ($totals->held_total ?? 0),
            'held_count' => (int) ($totals->held_count ?? 0),
            'earnings' => ResellerEarning::query()
                ->where('user_id', $member->id)
                ->with(['program.product', 'order:id,number'])
                ->latest('id')
                ->limit(20)
                ->get()
                ->map(fn (ResellerEarning $earning): array => [
                    'id' => $earning->id,
                    'amount' => (int) $earning->amount,
                    'currency' => (string) $earning->currency,
                    'rate_bps' => (int) $earning->rate_bps,
                    'status' => (string) $earning->status,
                    'product' => $earning->program?->product?->name,
                    'order_number' => $earning->order?->number,
                    'held_note' => $earning->hold_note,
                    'paid_at' => $earning->paid_at?->toIso8601String(),
                    'created_at' => $earning->created_at?->toIso8601String(),
                ])
                ->all(),
        ];
    }

    /**
     * The reseller catalogue, with the caller's own link on each row.
     *
     * @return list<array<string, mixed>>
     */
    public function catalogue(User $member, ?string $q = null, int $limit = 20): array
    {
        $mine = ResellerLink::query()->where('user_id', $member->id)->get()->keyBy('reseller_program_id');

        return ResellerProgram::query()
            ->visible()
            ->withCount('links')
            ->with(['product', 'vendor'])
            ->when($q !== null && trim($q) !== '', function ($query) use ($q): void {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], trim($q)).'%';

                $query->where(fn ($inner) => $inner
                    ->where('pitch', 'like', $like)
                    ->orWhereHas('product', fn ($product) => $product->where('name', 'like', $like)));
            })
            ->latest('id')
            ->limit(max(1, min(50, $limit)))
            ->get()
            ->map(function (ResellerProgram $program) use ($mine): array {
                $link = $mine->get($program->id);
                $product = $program->product;
                $price = (int) ($product?->effectivePrice() ?? 0);
                $share = max(0, $price - intdiv($price * ($program->vendor?->effectiveCommissionRate() ?? 0), 100));

                return [
                    'id' => $program->id,
                    'commission_bps' => (int) $program->commission_bps,
                    'commission_label' => self::percent((int) $program->commission_bps),
                    'per_sale' => $program->commissionOn($share),
                    'currency' => (string) ($product?->currency ?? $this->currency()),
                    'pitch' => $program->pitch,
                    'sales' => (int) $program->sales_count,
                    'clicks' => (int) $program->clicks_count,
                    'resellers' => (int) $program->links_count,
                    'product' => $product === null ? null : [
                        'id' => $product->id,
                        'name' => (string) $product->name,
                        'price' => $price,
                        'image' => $product->image_url,
                        'stock' => (int) $product->stock_quantity,
                    ],
                    'shop' => $program->vendor === null ? null : [
                        'id' => $program->vendor->id,
                        'name' => (string) $program->vendor->name,
                    ],
                    'my_link' => $link === null ? null : [
                        'id' => $link->id,
                        'token' => (string) $link->uuid,
                        'status' => (string) $link->status,
                        'url' => $link->shareUrl(),
                        'clicks' => (int) $link->clicks_count,
                        'sales' => (int) $link->sales_count,
                    ],
                ];
            })
            ->all();
    }

    /**
     * What a vendor has put into the programme, and what it has paid out.
     *
     * @return list<array<string, mixed>>
     */
    public function forVendor(Vendor $vendor): array
    {
        return ResellerProgram::query()
            ->where('vendor_id', $vendor->id)
            ->with(['product', 'links'])
            ->latest('id')
            ->get()
            ->map(fn (ResellerProgram $program): array => [
                'id' => $program->id,
                'status' => (string) $program->status,
                'commission_bps' => (int) $program->commission_bps,
                'commission_label' => self::percent((int) $program->commission_bps),
                'pitch' => $program->pitch,
                'review_note' => $program->review_note,
                'clicks' => (int) $program->clicks_count,
                'sales' => (int) $program->sales_count,
                'paid_total' => (int) $program->paid_total,
                'resellers' => $program->links->count(),
                'product' => $program->product === null ? null : [
                    'id' => $program->product->id,
                    'name' => (string) $program->product->name,
                    'price' => (int) $program->product->effectivePrice(),
                    'image' => $program->product->image_url,
                ],
            ])
            ->all();
    }

    public function paidThisMonth(User $member): int
    {
        return (int) ResellerEarning::query()
            ->where('user_id', $member->id)
            ->where('status', ResellerEarning::STATUS_PAID)
            ->where('paid_at', '>=', now()->startOfMonth())
            ->sum('amount');
    }

    public function heldCount(User $member): int
    {
        return ResellerEarning::query()
            ->where('user_id', $member->id)
            ->where('status', ResellerEarning::STATUS_PENDING)
            ->count();
    }

    public static function percent(int $bps): string
    {
        $value = $bps / 100;

        return number_format($value, $bps % 100 === 0 ? 0 : 2).'%';
    }

    /**
     * @return array<string, mixed>
     */
    private function linkRow(ResellerLink $link): array
    {
        $program = $link->program;

        return [
            'id' => $link->id,
            'token' => (string) $link->uuid,
            'status' => (string) $link->status,
            'url' => $link->shareUrl(),
            'clicks' => (int) $link->clicks_count,
            'sales' => (int) $link->sales_count,
            'commission_bps' => (int) ($program?->commission_bps ?? 0),
            'program_status' => (string) ($program?->status ?? ''),
            'product' => $program?->product === null ? null : [
                'id' => $program->product->id,
                'name' => (string) $program->product->name,
                'price' => (int) $program->product->effectivePrice(),
                'image' => $program->product->image_url,
            ],
            'shop' => $program?->vendor === null ? null : [
                'id' => $program->vendor->id,
                'name' => (string) $program->vendor->name,
            ],
        ];
    }

    /**
     * Move the money and post the counters. The caller owns the transaction.
     */
    private function pay(ResellerEarning $earning, Order $order, User $member, ?User $releaser = null): void
    {
        $number = (string) $order->number;

        $transaction = $this->wallets->credit(
            $member,
            (int) $earning->amount,
            WalletTransaction::REASON_RESELLER_EARNING,
            $earning,
            'Reseller commission for '.$number,
            [
                'order_id' => $earning->order_id,
                'reseller_program_id' => $earning->reseller_program_id,
                'released_by' => $releaser?->id,
            ],
        );

        $earning->forceFill([
            'status' => ResellerEarning::STATUS_PAID,
            'wallet_transaction_id' => $transaction->id,
            'paid_at' => now(),
            'hold_note' => $releaser === null ? $earning->hold_note : 'Released by Atutu.',
        ])->save();

        $earning->program?->increment('sales_count');
        $earning->program?->increment('paid_total', (int) $earning->amount);
        $earning->link?->increment('sales_count');

        $this->notifications->notify(
            (int) $earning->user_id,
            'reseller.earning',
            'Commission earned',
            Money::format((int) $earning->amount, (string) $earning->currency).' for order '.$number.' is in your wallet.',
            [
                'reseller_earning_id' => $earning->id,
                'order_id' => $earning->order_id,
                'amount' => (int) $earning->amount,
            ],
        );
    }

    private function overCap(User $member, int $amount): bool
    {
        $cap = $this->monthlyCap();

        return $cap > 0 && $this->paidThisMonth($member) + $amount > $cap;
    }

    private function assertRate(int $bps): int
    {
        $rate = (int) $bps;

        if ($rate < $this->minBps() || $rate > $this->maxBps()) {
            throw ValidationException::withMessages([
                'commission_bps' => ['Choose a commission between '.self::percent($this->minBps()).' and '.self::percent($this->maxBps()).'.'],
            ]);
        }

        return $rate;
    }

    private function assertEnabled(): void
    {
        if (! $this->enabled()) {
            throw ValidationException::withMessages([
                'reseller' => ['Reseller programmes are switched off.'],
            ]);
        }
    }

    private function cleanPitch(?string $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' ? null : mb_substr($text, 0, 280);
    }
}
