<?php

namespace App\Modules\Shop\Exceptions;

use App\Modules\Shop\Models\Coupon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class CouponException extends ValidationException
{
    public const INVALID_CODE = 'invalid_code';

    public const INACTIVE = 'inactive';

    public const NOT_STARTED = 'not_started';

    public const EXPIRED = 'expired';

    public const USAGE_LIMIT = 'usage_limit';

    public const USER_LIMIT = 'user_limit';

    public const MEMBERS_ONLY = 'members_only';

    public const MIN_SPEND = 'min_spend';

    public const NOT_APPLICABLE = 'not_applicable';

    public const SELLER_UNAVAILABLE = 'seller_unavailable';

    /**
     * Human-readable copy for each machine reason code.
     *
     * @var array<string, string>
     */
    public const MESSAGES = [
        self::INVALID_CODE => 'This coupon code is not valid.',
        self::INACTIVE => 'This coupon is no longer active.',
        self::NOT_STARTED => 'This coupon is not available yet.',
        self::EXPIRED => 'This coupon has expired.',
        self::USAGE_LIMIT => 'This coupon has reached its usage limit.',
        self::USER_LIMIT => 'You have already used this coupon.',
        self::MEMBERS_ONLY => 'This coupon is available to members only.',
        self::MIN_SPEND => 'Your cart does not meet the minimum spend for this coupon.',
        self::NOT_APPLICABLE => 'This coupon does not apply to the items in your cart.',
        self::SELLER_UNAVAILABLE => 'The seller for this coupon is no longer available.',
    ];

    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly ?int $couponId = null,
    ) {
        $validator = Validator::make([], []);
        $validator->errors()->add('coupon_code', $message);

        parent::__construct($validator);
    }

    public static function for(string $reason, ?string $message = null, ?Coupon $coupon = null): self
    {
        return new self(
            $reason,
            $message ?? (self::MESSAGES[$reason] ?? self::MESSAGES[self::INVALID_CODE]),
            $coupon?->id,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return [
            'valid' => false,
            'reason' => $this->reason,
            'message' => $this->errors()['coupon_code'][0] ?? null,
            'coupon_id' => $this->couponId,
        ];
    }
}
