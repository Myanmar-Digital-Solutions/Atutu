<?php

namespace App\Modules\Mingalarpar\Platform;

use App\Modules\Mingalarpar\Models\MingalarparCard;
use App\Modules\Mingalarpar\Services\MingalarparTokenService;
use App\Modules\MiniApps\Platform\CapabilityRequest;
use App\Modules\MiniApps\Platform\CapabilityResult;
use App\Modules\MiniApps\Platform\Contracts\CapabilityHandler;

/**
 * Reports the standing a member carries on their Mingalarpar card.
 */
final class CheckMingalarparCard implements CapabilityHandler
{
    public function __construct(private readonly MingalarparTokenService $tokens) {}

    public function capability(): string
    {
        return 'mingalarpar.check';
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'user_id' => ['sometimes', 'integer', 'min:1'],
            'token' => ['nullable', 'string', 'max:120'],
        ];
    }

    public function handle(CapabilityRequest $request): CapabilityResult
    {
        $token = $request->string('token');

        if ($token !== null) {
            $payload = $this->tokens->parse($token);
            $card = MingalarparCard::query()->with('tier')->find($payload['card_id'] ?? null);
        } else {
            $member = $request->has('user_id') ? $request->user('user_id') : $request->actor;

            if ($member === null) {
                return CapabilityResult::denied('mingalarpar.check needs a member or a card token.');
            }

            $card = MingalarparCard::query()
                ->where('user_id', $member->id)
                ->current()
                ->with('tier')
                ->latest('id')
                ->first();
        }

        if ($card === null) {
            return CapabilityResult::ok(['holds' => false], 'No current card.');
        }

        return CapabilityResult::ok([
            'holds' => true,
            'card_id' => $card->id,
            'card_number' => $card->card_number,
            'expires_at' => $card->expires_at?->toIso8601String(),
            'tier' => array_filter([
                'key' => $card->tier?->key,
                'name' => $card->tier?->name,
                'rank' => (int) ($card->tier?->rank ?? 0),
                'discount_percent' => $card->tier?->discount_percent,
                'max_discount' => $card->tier?->max_discount,
            ]),
        ], 'Card found.');
    }
}
