<?php

namespace App\Modules\Shop\Services;

use App\Modules\Shop\Exceptions\CouponException;
use App\Modules\Shop\Models\Coupon;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class CouponService
{
    public const STATUS_AVAILABLE = 'available';

    public const STATUS_USED = 'used';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_UPCOMING = 'upcoming';

    public const STATUS_PAUSED = 'paused';

    public const STATUSES = [
        self::STATUS_AVAILABLE,
        self::STATUS_USED,
        self::STATUS_EXPIRED,
        self::STATUS_UPCOMING,
        self::STATUS_PAUSED,
    ];

    /**
     * Coupons the customer can still redeem.
     *
     * @return Collection<int, Coupon>
     */
    public function availableFor(User $user, bool $isMember): Collection
    {
        return $this->walletFor($user, $isMember, self::STATUS_AVAILABLE)['coupons'];
    }

    /**
     * Customer coupon wallet, grouped into lifecycle statuses.
     *
     * @return array{coupons: Collection<int, Coupon>, counts: array<string, int>}
     */
    public function walletFor(User $user, bool $isMember, string $status = self::STATUS_AVAILABLE): array
    {
        $coupons = $this->queryFor($user)->get();

        $coupons->each(function (Coupon $coupon) use ($user, $isMember): void {
            $coupon->setAttribute('user_status', $coupon->userStatus($user));
            $coupon->setAttribute('uses_by_user', $coupon->usesBy($user));

            $unavailable = $coupon->availabilityFor($user, $isMember);

            $coupon->setAttribute('can_redeem', $unavailable === null);
            $coupon->setAttribute('unavailable_reason', $unavailable['reason'] ?? null);
            $coupon->setAttribute('unavailable_message', $unavailable['message'] ?? null);
        });

        $counts = [
            'all' => $coupons->count(),
            self::STATUS_AVAILABLE => $coupons->where('can_redeem', true)->count(),
            self::STATUS_USED => $coupons->where('user_status', self::STATUS_USED)->count(),
            self::STATUS_EXPIRED => $coupons->where('user_status', self::STATUS_EXPIRED)->count(),
            self::STATUS_UPCOMING => $coupons->where('user_status', self::STATUS_UPCOMING)->count(),
            self::STATUS_PAUSED => $coupons->where('user_status', self::STATUS_PAUSED)->count(),
        ];

        if (in_array($status, self::STATUSES, true)) {
            $coupons = $status === self::STATUS_AVAILABLE
                ? $coupons->where('can_redeem', true)
                : $coupons->where('user_status', $status);
        }

        return [
            'coupons' => $coupons->values(),
            'counts' => $counts,
        ];
    }

    public function findByCode(string $code): ?Coupon
    {
        return Coupon::query()
            ->with(['vendor', 'category', 'product'])
            ->where('code', strtoupper(trim($code)))
            ->first();
    }

    /**
     * Resolve a code and assert every non-cart rule.
     */
    public function resolveForUser(User $user, string $code, bool $isMember): Coupon
    {
        $coupon = $this->findByCode($code);

        if ($coupon === null) {
            throw CouponException::for(CouponException::INVALID_CODE);
        }

        $this->assertAvailable($coupon, $user, $isMember);

        return $coupon;
    }

    public function assertAvailable(Coupon $coupon, User $user, bool $isMember): void
    {
        $unavailable = $coupon->availabilityFor($user, $isMember);

        if ($unavailable !== null) {
            throw CouponException::for($unavailable['reason'], $unavailable['message'], $coupon);
        }
    }

    /**
     * Cart-specific rules: minimum spend and catalog scope.
     *
     * @param  array<int, array{product: \App\Modules\Shop\Models\Product, line_total: int}>  $lines
     * @return array{reason: string, message: string}|null
     */
    public function cartIssue(Coupon $coupon, array $lines, int $subtotal): ?array
    {
        if ($subtotal < $coupon->min_subtotal) {
            $currency = (string) config('atutu.shop.currency', 'MMK');

            return [
                'reason' => CouponException::MIN_SPEND,
                'message' => 'This coupon requires a minimum spend of '
                    .Money::format($coupon->min_subtotal, $currency).'.',
            ];
        }

        foreach ($lines as $line) {
            if ($coupon->matchesProduct($line['product'])) {
                return null;
            }
        }

        return [
            'reason' => CouponException::NOT_APPLICABLE,
            'message' => CouponException::MESSAGES[CouponException::NOT_APPLICABLE],
        ];
    }

    /**
     * @return Builder<Coupon>
     */
    private function queryFor(User $user): Builder
    {
        return Coupon::query()
            ->with([
                'vendor:id,name,status',
                'category:id,name',
                'product:id,name',
            ])
            ->withCount([
                'redemptions as user_redemptions_count' => fn (Builder $query) => $query->where('user_id', $user->id),
            ])
            ->orderByRaw('ends_at IS NULL')
            ->orderBy('ends_at')
            ->orderBy('id');
    }
}
