<?php

namespace App\Modules\Awards\Services;

use App\Modules\Awards\Models\AwardVote;
use App\Modules\Users\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The blunt instruments against a bought award.
 *
 * None of this is a guarantee — a determined fan farm with real SIM-registered
 * accounts defeats any rate limiter. What it does is make the cheap attacks cost
 * something and leave a trail, so the honest answer to "was tonight rigged?" is a
 * reviewable ledger instead of a shrug.
 *
 * The last line of defence is not here at all: it is the unique index on
 * (round, member, nominee, source, vote_day), which makes an over-issued free vote a
 * database error rather than a bug in this class.
 */
final class VoteGuard
{
    /**
     * A salted, non-reversible stand-in for the caller's address. Enough to group a
     * vote farm, not enough to identify anyone from the votes table alone.
     */
    public function ipHash(?Request $request): ?string
    {
        $ip = $request?->ip();

        if (! is_string($ip) || $ip === '') {
            return null;
        }

        return hash_hmac('sha256', $ip, (string) config('app.key'));
    }

    /**
     * A coarse device handle. The mobile client can send a real installation id;
     * without one, a fingerprint of the user agent is the best available signal.
     */
    public function deviceLabel(?Request $request): ?string
    {
        $declared = $request?->header('X-Atutu-Device-Id');

        if (is_string($declared) && $declared !== '') {
            return substr(hash_hmac('sha256', $declared, (string) config('app.key')), 0, 64);
        }

        $agent = (string) $request?->userAgent();

        return $agent === '' ? null : substr(hash_hmac('sha256', $agent, (string) config('app.key')), 0, 64);
    }

    /**
     * @return array{allowed: bool, reason: string|null, message: string|null}
     */
    public function check(User $user, ?string $ipHash, int $requestedVotes): array
    {
        $minAge = (int) config('atutu.awards.fraud.min_account_age_minutes', 0);

        if ($minAge > 0 && $user->created_at !== null && $user->created_at->gt(now()->subMinutes($minAge))) {
            return $this->deny('too_new', 'This account is too new to vote. Try again shortly.');
        }

        $perMinute = (int) config('atutu.awards.fraud.votes_per_minute', 6);

        if (RateLimiter::tooManyAttempts('awards-vote:'.$user->id, max(1, $perMinute))) {
            return $this->deny('too_fast', 'You are voting too quickly. Wait a moment.');
        }

        $perHour = (int) config('atutu.awards.fraud.nominees_per_hour', 60);
        $distinct = AwardVote::query()
            ->where('user_id', $user->id)
            ->where('created_at', '>=', now()->subHour())
            ->distinct()
            ->count('award_nominee_id');

        if ($distinct >= $perHour) {
            return $this->deny('ballot_cap', 'You have reached the limit of nominees you can support this hour.');
        }

        if ($ipHash !== null && $this->addressIsCrowded($ipHash)) {
            return $this->deny('crowded_address', 'Too many accounts are voting from this network. Please vote again later.');
        }

        RateLimiter::hit('awards-vote:'.$user->id, 60);

        return ['allowed' => true, 'reason' => null, 'message' => null];
    }

    /**
     * One ballot per member is the rule; N accounts behind one address is how that
     * rule gets industrialised.
     */
    private function addressIsCrowded(string $ipHash): bool
    {
        $limit = (int) config('atutu.awards.fraud.ip_members_per_window', 8);
        $window = max(1, (int) config('atutu.awards.fraud.ip_window_minutes', 60));

        return AwardVote::query()
            ->where('ip_hash', $ipHash)
            ->where('created_at', '>=', now()->subMinutes($window))
            ->distinct()
            ->count('user_id') >= $limit;
    }

    /**
     * @return array{allowed: bool, reason: string, message: string}
     */
    private function deny(string $reason, string $message): array
    {
        return ['allowed' => false, 'reason' => $reason, 'message' => $message];
    }
}
