<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Services;

use App\Modules\Rewards\Models\RewardMerchant;
use App\Modules\Rewards\Models\RewardOutlet;
use App\Modules\Rewards\Models\RewardVoucher;
use App\Modules\Rewards\Support\VoucherCode;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * One-time, dated vouchers. A voucher is issued to a member or to the whole
 * network, scoped to a merchant or not, and redeemed at a till with the member's
 * card or app. Redemption is guarded by status, expiry, merchant scope and the
 * minimum spend, and a redeemed voucher can never be redeemed twice.
 */
class RewardVoucherService
{
    /**
     * @param  array{
     *     title: string,
     *     title_my?: string|null,
     *     body?: string|null,
     *     kind?: string,
     *     value_amount?: int|null,
     *     value_points?: int|null,
     *     points_cost?: int|null,
     *     min_spend?: int,
     *     expires_at?: string|Carbon|null,
     *     one_time?: bool,
     * }  $data
     */
    public function issue(
        ?User $user,
        array $data,
        ?RewardMerchant $merchant = null,
        ?RewardOutlet $outlet = null,
        string $issuedBy = RewardVoucher::ISSUER_SYSTEM,
        ?string $sourceReference = null,
    ): RewardVoucher {
        $kind = (string) ($data['kind'] ?? RewardVoucher::KIND_CASH);

        if (! in_array($kind, RewardVoucher::KINDS, true)) {
            throw ValidationException::withMessages(['kind' => ['That voucher type is not supported.']]);
        }

        $title = trim((string) ($data['title'] ?? ''));

        if ($title === '') {
            throw ValidationException::withMessages(['title' => ['A voucher needs a title.']]);
        }

        $expiresAt = isset($data['expires_at']) && $data['expires_at'] !== null
            ? Carbon::parse($data['expires_at'])
            // A voucher issued without a date still lapses, on the programme's own
            // horizon, so nothing stays redeemable forever by accident.
            : now()->addDays((int) config('atutu.rewards.voucher_ttl_days', 90))->endOfDay();

        return RewardVoucher::query()->create([
            'code' => VoucherCode::generate(),
            'user_id' => $user?->id,
            'merchant_id' => $merchant?->id,
            'outlet_id' => $outlet?->id,
            'kind' => $kind,
            'title' => $title,
            'title_my' => $data['title_my'] ?? null,
            'body' => $data['body'] ?? null,
            'value_amount' => $data['value_amount'] ?? null,
            'value_points' => $data['value_points'] ?? null,
            'points_cost' => $data['points_cost'] ?? null,
            'min_spend' => (int) ($data['min_spend'] ?? 0),
            'one_time' => (bool) ($data['one_time'] ?? true),
            'status' => RewardVoucher::STATUS_ISSUED,
            'issued_at' => now(),
            'expires_at' => $expiresAt,
            'issued_by' => $issuedBy,
            'source_reference' => $sourceReference,
        ]);
    }

    /**
     * Redeem a code at a till. The member presents the card or the app; the outlet
     * is optional so an online redemption can record the order instead.
     */
    public function redeem(
        User $user,
        string $code,
        ?RewardOutlet $outlet = null,
        ?int $orderId = null,
        int $spendAmount = 0,
    ): RewardVoucher {
        $code = strtoupper(trim($code));

        $voucher = RewardVoucher::query()->where('code', $code)->first();

        if ($voucher === null) {
            throw ValidationException::withMessages(['code' => ['That voucher code is not recognised.']]);
        }

        // A lapsed voucher is closed before the refusal is raised. The refusal
        // rolls its transaction back, so closing it inside would leave the row
        // reading `issued` forever.
        if ($voucher->status === RewardVoucher::STATUS_ISSUED && $voucher->isExpired()) {
            RewardVoucher::query()->whereKey($voucher->id)->update(['status' => RewardVoucher::STATUS_EXPIRED]);
            $voucher->status = RewardVoucher::STATUS_EXPIRED;
        }

        $voucherId = (int) $voucher->id;

        return DB::transaction(function () use ($user, $voucherId, $outlet, $orderId, $spendAmount): RewardVoucher {
            $voucher = RewardVoucher::query()->whereKey($voucherId)->lockForUpdate()->first();

            if ($voucher === null) {
                throw ValidationException::withMessages(['code' => ['That voucher code is not recognised.']]);
            }

            if ($voucher->user_id !== null && $voucher->user_id !== $user->id) {
                throw ValidationException::withMessages(['code' => ['That voucher belongs to another member.']]);
            }

            if ($voucher->status === RewardVoucher::STATUS_REDEEMED) {
                throw ValidationException::withMessages([
                    'code' => ['This voucher was already redeemed on '.optional($voucher->redeemed_at)->format('d M Y').''],
                ]);
            }

            if ($voucher->status === RewardVoucher::STATUS_CANCELLED) {
                throw ValidationException::withMessages(['code' => ['This voucher has been cancelled.']]);
            }

            if ($voucher->isExpired()) {
                throw ValidationException::withMessages([
                    'code' => ['This voucher expired on '.optional($voucher->expires_at)->format('d M Y').''],
                ]);
            }

            if ($voucher->merchant_id !== null && $outlet !== null && $outlet->merchant_id !== $voucher->merchant_id) {
                throw ValidationException::withMessages([
                    'outlet_id' => ['This voucher is only valid at '.$voucher->merchant?->name.'.'],
                ]);
            }

            if ($voucher->outlet_id !== null && $outlet !== null && $outlet->id !== $voucher->outlet_id) {
                throw ValidationException::withMessages(['outlet_id' => ['This voucher is only valid at one outlet.']]);
            }

            if ($voucher->min_spend > 0 && $spendAmount > 0 && $spendAmount < $voucher->min_spend) {
                throw ValidationException::withMessages([
                    'spend_amount' => ['Spend at least '.number_format($voucher->min_spend).' to use this voucher.'],
                ]);
            }

            $voucher->status = RewardVoucher::STATUS_REDEEMED;
            $voucher->redeemed_at = now();
            $voucher->redeemed_outlet_id = $outlet?->id;
            $voucher->redeemed_order_id = $orderId;
            $voucher->save();

            return $voucher;
        });
    }

    /**
     * Flip issued vouchers whose date has passed. Returns how many were closed.
     */
    public function expireOverdue(): int
    {
        return RewardVoucher::query()
            ->where('status', RewardVoucher::STATUS_ISSUED)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now())
            ->update(['status' => RewardVoucher::STATUS_EXPIRED]);
    }

    public function cancel(RewardVoucher $voucher, ?string $note = null): RewardVoucher
    {
        $voucher->status = RewardVoucher::STATUS_CANCELLED;
        $voucher->save();

        return $voucher;
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(RewardVoucher $voucher): array
    {
        return [
            'id' => (int) $voucher->id,
            'code' => $voucher->code,
            'kind' => $voucher->kind,
            'title' => $voucher->title,
            'title_my' => $voucher->title_my,
            'body' => $voucher->body,
            'value_amount' => $voucher->value_amount,
            'value_points' => $voucher->value_points,
            'points_cost' => $voucher->points_cost,
            'min_spend' => (int) $voucher->min_spend,
            'one_time' => (bool) $voucher->one_time,
            'status' => $voucher->status,
            'issued_at' => $voucher->issued_at?->toIso8601String(),
            'expires_at' => $voucher->expires_at?->toIso8601String(),
            'redeemed_at' => $voucher->redeemed_at?->toIso8601String(),
            'merchant' => $voucher->merchant !== null ? [
                'id' => (int) $voucher->merchant->id,
                'slug' => $voucher->merchant->slug,
                'name' => $voucher->merchant->name,
                'name_my' => $voucher->merchant->name_my,
            ] : null,
            'outlet' => $voucher->outlet !== null ? [
                'id' => (int) $voucher->outlet->id,
                'name' => $voucher->outlet->name,
                'city' => $voucher->outlet->city,
            ] : null,
            'issued_by' => $voucher->issued_by,
        ];
    }
}