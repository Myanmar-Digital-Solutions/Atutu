<?php

namespace App\Modules\Awards\Platform;

use App\Modules\Awards\Models\AwardNominee;
use App\Modules\Awards\Services\BallotService;
use App\Modules\MiniApps\Platform\CapabilityRequest;
use App\Modules\MiniApps\Platform\CapabilityResult;
use App\Modules\MiniApps\Platform\Contracts\CapabilityHandler;

/**
 * Lets another mini app spend a fan's ballot on their behalf.
 *
 * A show page, an artist card or a campaign can all say "vote", but only this door
 * counts it, so the allowance, the price and the fraud ledger stay in one place
 * however the vote was reached. A cross-app ballot arrives without a device or
 * address fingerprint, which is exactly why the free allowance — not the caller's
 * good intentions — is what caps it.
 */
final class CastVote implements CapabilityHandler
{
    public function __construct(private readonly BallotService $ballots) {}

    public function capability(): string
    {
        return 'awards.vote';
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'nominee_id' => ['required', 'integer', 'min:1'],
            'votes' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ];
    }

    public function handle(CapabilityRequest $request): CapabilityResult
    {
        $actor = $request->actor;

        if ($actor === null) {
            return CapabilityResult::denied('awards.vote needs a signed-in member.');
        }

        $nominee = AwardNominee::query()->find((int) $request->required('nominee_id'));

        if ($nominee === null) {
            return CapabilityResult::failed('No such nominee.', 422, ['nominee_id' => (int) $request->input('nominee_id')]);
        }

        return CapabilityResult::ok(
            $this->ballots->cast($nominee, $actor, (int) ($request->int('votes') ?? 1), null, $request->idempotencyKey),
            'Your vote counted.',
        );
    }
}
