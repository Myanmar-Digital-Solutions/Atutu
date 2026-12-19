<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Services;

use App\Modules\Rewards\Models\RewardMemberCard;
use App\Modules\Rewards\Support\CardNumber;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The City Rewards card, physical or on screen. A member holds one usable number
 * at a time; replacing it retires the old number rather than editing it, so the
 * till can still read a card printed last year.
 */
class RewardMemberCardService
{
    public function current(User $user): ?RewardMemberCard
    {
        return RewardMemberCard::query()
            ->where('user_id', $user->id)
            ->latest('id')
            ->first();
    }

    public function issue(User $user): RewardMemberCard
    {
        return DB::transaction(function () use ($user): RewardMemberCard {
            $active = RewardMemberCard::query()
                ->where('user_id', $user->id)
                ->usable()
                ->lockForUpdate()
                ->first();

            if ($active !== null) {
                return $active;
            }

            $card = RewardMemberCard::query()->create([
                'user_id' => $user->id,
                'card_number' => CardNumber::generate((int) config('atutu.rewards.card_digits', 12)),
                'status' => RewardMemberCard::STATUS_ACTIVE,
                'issued_at' => now(),
            ]);

            $card->qr_payload = $this->qrPayload($card->card_number);
            $card->save();

            return $card;
        });
    }

    public function suspend(User $user): RewardMemberCard
    {
        $card = $this->requireUsable($user);

        $card->status = RewardMemberCard::STATUS_SUSPENDED;
        $card->suspended_at = now();
        $card->save();

        return $card;
    }

    public function replace(User $user): RewardMemberCard
    {
        return DB::transaction(function () use ($user): RewardMemberCard {
            // A suspended card is the one a member most wants retired, so replace
            // retires any card that has not already been replaced.
            $old = RewardMemberCard::query()
                ->where('user_id', $user->id)
                ->where('status', '!=', RewardMemberCard::STATUS_REPLACED)
                ->latest('id')
                ->first();

            if ($old === null) {
                throw ValidationException::withMessages(['card' => ['You do not have a City Rewards card to replace yet.']]);
            }

            // Retire the number before issuing so `issue` cannot hand the same
            // card back, then link it forward for the audit trail.
            $old->status = RewardMemberCard::STATUS_REPLACED;
            $old->suspended_at = now();
            $old->save();

            $new = $this->issue($user);

            $old->replaced_by_id = $new->id;
            $old->save();

            return $new;
        });
    }

    /**
     * Find a card by the number printed on it or by the QR payload scanned at the
     * till, so staff can look a member up either way.
     */
    public function resolve(string $code): ?RewardMemberCard
    {
        $code = strtoupper(trim($code));

        if ($code === '') {
            return null;
        }

        return RewardMemberCard::query()
            ->where('card_number', $code)
            ->orWhere('qr_payload', $code)
            ->latest('id')
            ->first();
    }

    public function qrPayload(string $cardNumber): string
    {
        $digest = hash_hmac('sha256', $cardNumber, (string) config('app.key'));

        return 'cityrewards://card/'.$cardNumber.'.'.substr($digest, 0, 16);
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(?RewardMemberCard $card): array
    {
        if ($card === null) {
            return [
                'has_card' => false,
                'card_number' => null,
                'masked_number' => null,
                'status' => null,
                'qr_payload' => null,
                'issued_at' => null,
            ];
        }

        $number = (string) $card->card_number;

        return [
            'has_card' => true,
            'id' => (int) $card->id,
            'card_number' => $number,
            'masked_number' => '**** **** **** '.substr($number, -4),
            'status' => $card->status,
            'qr_payload' => $card->qr_payload,
            'issued_at' => $card->issued_at?->toIso8601String(),
            'suspended_at' => $card->suspended_at?->toIso8601String(),
        ];
    }

    private function requireUsable(User $user): RewardMemberCard
    {
        $card = RewardMemberCard::query()
            ->where('user_id', $user->id)
            ->usable()
            ->latest('id')
            ->first();

        if ($card === null) {
            throw ValidationException::withMessages(['card' => ['You do not have an active City Rewards card yet.']]);
        }

        return $card;
    }
}