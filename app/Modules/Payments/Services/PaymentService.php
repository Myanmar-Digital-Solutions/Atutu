<?php

namespace App\Modules\Payments\Services;

use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\PaymentGatewayManager;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PaymentService
{
    public function __construct(private readonly PaymentGatewayManager $gateways) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function createMethod(User $user, array $data): PaymentMethod
    {
        $gateway = $this->gateways->driver();
        $tokenized = $gateway->tokenize($data);
        $requiresReview = PaymentMethod::requiresReview((string) $data['type']);

        return DB::transaction(function () use ($user, $data, $gateway, $tokenized, $requiresReview): PaymentMethod {
            $method = $user->paymentMethods()->create([
                'type' => $data['type'],
                'provider' => $data['provider'] ?? $gateway->name(),
                'token' => $tokenized['token'],
                'brand' => $tokenized['brand'],
                'last4' => $tokenized['last4'],
                'holder_name' => $data['holder_name'] ?? null,
                'exp_month' => $tokenized['exp_month'],
                'exp_year' => $tokenized['exp_year'],
                'is_default' => false,
                'status' => $requiresReview
                    ? PaymentMethod::STATUS_PENDING_REVIEW
                    : PaymentMethod::STATUS_ACTIVE,
                'receipt_path' => $data['receipt_path'] ?? null,
            ]);

            // Bank and wallet accounts stay out of the default slot until an
            // administrator has verified the uploaded proof.
            if ($requiresReview) {
                return $method->refresh();
            }

            $hasDefault = $user->paymentMethods()
                ->where('is_default', true)
                ->whereKeyNot($method->id)
                ->exists();

            if (($data['is_default'] ?? false) === true || ! $hasDefault) {
                $this->setDefault($user, $method);
            }

            return $method->refresh();
        });
    }

    public function approveMethod(PaymentMethod $method, User $reviewer): PaymentMethod
    {
        if (! $method->isPendingReview()) {
            throw ValidationException::withMessages([
                'payment_method' => ['This payment method is not waiting for review.'],
            ]);
        }

        return DB::transaction(function () use ($method, $reviewer): PaymentMethod {
            $method->forceFill([
                'status' => PaymentMethod::STATUS_ACTIVE,
                'reviewed_at' => now(),
                'reviewed_by' => $reviewer->id,
                'review_note' => null,
            ])->save();

            $hasDefault = $method->user->paymentMethods()
                ->where('status', PaymentMethod::STATUS_ACTIVE)
                ->where('is_default', true)
                ->exists();

            if (! $hasDefault) {
                $method->forceFill(['is_default' => true])->save();
            }

            return $method->refresh();
        });
    }

    public function rejectMethod(
        PaymentMethod $method,
        User $reviewer,
        string $reason,
    ): PaymentMethod {
        if (! $method->isPendingReview()) {
            throw ValidationException::withMessages([
                'payment_method' => ['This payment method is not waiting for review.'],
            ]);
        }

        $method->forceFill([
            'status' => PaymentMethod::STATUS_REJECTED,
            'review_note' => $reason,
            'reviewed_at' => now(),
            'reviewed_by' => $reviewer->id,
        ])->save();

        return $method->refresh();
    }

    public function setDefault(User $user, PaymentMethod $method): PaymentMethod
    {
        if ($method->user_id !== $user->id) {
            abort(404);
        }

        if (! $method->isActive()) {
            throw ValidationException::withMessages([
                'payment_method_id' => ['This payment method is no longer active.'],
            ]);
        }

        DB::transaction(function () use ($user, $method): void {
            $user->paymentMethods()->update(['is_default' => false]);
            $method->forceFill(['is_default' => true])->save();
        });

        return $method->refresh();
    }

    public function revoke(User $user, PaymentMethod $method): void
    {
        if ($method->user_id !== $user->id) {
            abort(404);
        }

        DB::transaction(function () use ($user, $method): void {
            $wasDefault = $method->is_default;

            $method->forceFill([
                'status' => PaymentMethod::STATUS_REVOKED,
                'is_default' => false,
            ])->save();

            if (! $wasDefault) {
                return;
            }

            $replacement = $user->paymentMethods()
                ->where('status', PaymentMethod::STATUS_ACTIVE)
                ->latest('id')
                ->first();

            $replacement?->forceFill(['is_default' => true])->save();
        });
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function charge(
        User $user,
        ?PaymentMethod $method,
        int $amount,
        string $description,
        ?Model $subject = null,
        array $metadata = [],
    ): Payment {
        if ($amount <= 0) {
            throw ValidationException::withMessages([
                'amount' => ['The amount must be greater than zero.'],
            ]);
        }

        if ($method !== null && (! $method->isActive() || $method->user_id !== $user->id)) {
            throw ValidationException::withMessages([
                'payment_method_id' => ['Choose an active payment method that belongs to you.'],
            ]);
        }

        $gateway = $this->gateways->driver();

        $payment = Payment::query()->create([
            'user_id' => $user->id,
            'payment_method_id' => $method?->id,
            'gateway' => $gateway->name(),
            'amount' => $amount,
            'currency' => (string) config('atutu.payments.currency', 'ATT'),
            'status' => Payment::STATUS_PENDING,
            'description' => Str::limit($description, 255, ''),
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'metadata' => $metadata === [] ? null : $metadata,
        ]);

        try {
            $result = $gateway->charge([
                'amount' => $amount,
                'currency' => $payment->currency,
                'token' => $method?->token,
                'description' => $description,
                'metadata' => $metadata,
            ]);
        } catch (\Throwable $exception) {
            $result = [
                'status' => 'failed',
                'reference' => null,
                'message' => $exception->getMessage(),
            ];
        }

        if (($result['status'] ?? 'failed') === 'succeeded') {
            $payment->forceFill([
                'status' => Payment::STATUS_SUCCEEDED,
                'gateway_reference' => $result['reference'] ?? null,
                'paid_at' => now(),
            ])->save();
        } else {
            $payment->forceFill([
                'status' => Payment::STATUS_FAILED,
                'failure_reason' => Str::limit(
                    (string) ($result['message'] ?? 'Payment failed.'),
                    255,
                    '',
                ),
            ])->save();
        }

        return $payment->refresh();
    }

    public function refund(Payment $payment, ?int $amount = null, ?string $reason = null): Payment
    {
        return DB::transaction(function () use ($payment, $amount, $reason): Payment {
            $locked = Payment::query()->lockForUpdate()->findOrFail($payment->getKey());

            $refundedTotal = (int) ($locked->metadata['refunded_total'] ?? 0);
            $remaining = (int) $locked->amount - $refundedTotal;

            if ($remaining <= 0 || $locked->isRefunded()) {
                throw ValidationException::withMessages([
                    'payment' => ['This payment was already fully refunded.'],
                ]);
            }

            if (! $locked->isSucceeded()) {
                throw ValidationException::withMessages([
                    'payment' => ['Only successful payments can be refunded.'],
                ]);
            }

            if ($amount !== null && $amount > $remaining) {
                throw ValidationException::withMessages([
                    'amount' => ['Refund amount exceeds the remaining refundable balance of '.$remaining.'.'],
                ]);
            }

            $amount = $amount ?? $remaining;

            if ($locked->gateway !== 'wallet') {
                $gateway = $this->gateways->driver($locked->gateway);
                $result = $gateway->refund(
                    (string) $locked->gateway_reference,
                    $amount,
                    ['reason' => $reason],
                );

                if (($result['status'] ?? 'failed') !== 'succeeded') {
                    throw ValidationException::withMessages([
                        'refund' => ['The payment provider could not complete the refund.'],
                    ]);
                }
            }

            $metadata = $locked->metadata ?? [];
            $metadata['refunded_total'] = $refundedTotal + $amount;
            $fullyRefunded = $metadata['refunded_total'] >= (int) $locked->amount;

            $locked->forceFill([
                'status' => $fullyRefunded ? Payment::STATUS_REFUNDED : Payment::STATUS_SUCCEEDED,
                'refunded_at' => $fullyRefunded ? now() : $locked->refunded_at,
                'metadata' => $metadata,
            ])->save();

            return $locked->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function recordWalletCharge(
        User $user,
        int $amount,
        string $description,
        ?Model $subject = null,
        array $metadata = [],
    ): Payment {
        return Payment::query()->create([
            'user_id' => $user->id,
            'payment_method_id' => null,
            'gateway' => 'wallet',
            'gateway_reference' => 'wallet_'.Str::random(24),
            'amount' => $amount,
            'currency' => (string) config('atutu.wallet.currency', 'ATT'),
            'status' => Payment::STATUS_SUCCEEDED,
            'description' => Str::limit($description, 255, ''),
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'metadata' => $metadata === [] ? null : $metadata,
            'paid_at' => now(),
        ]);
    }
}
