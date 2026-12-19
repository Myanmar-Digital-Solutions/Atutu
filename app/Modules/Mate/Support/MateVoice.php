<?php

namespace App\Modules\Mate\Support;

use App\Modules\Mate\Events\MateMatched;
use App\Modules\Mate\Models\MateMatch;
use App\Modules\Mate\Models\MateProfile;
use App\Modules\Mate\Models\MateSwipe;
use App\Modules\Mate\Models\MateVoiceSession;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The voice game: stand out by your voice.
 *
 * Two strangers are paired, each hears the other's recorded intro before the timer starts, and
 * they get a short budget to talk. When the budget runs out both are asked the same question: keep
 * this person, or let them go. A yes from both is a match, exactly as in the soul deck.
 *
 * Mate carries no audio of its own and mints no Call row. The platform's call stack is anchored to
 * a direct conversation, and a date between two strangers has none — so this screen is the pairing,
 * the intro recordings and the budget, and `present` reveals the peer's real id only once a date is
 * live, which is the earliest moment a thread could exist. Duplicating WebRTC inside Mate would
 * mean two call stacks, and only one of them would ever get fixed.
 */
final class MateVoice
{
    public function __construct(
        private readonly MateAccess $access,
        private readonly MateThreads $threads,
    ) {}

    /**
     * The seat the member left open, without spending a queue slot for the look.
     *
     * Opening the voice game must not enrol anybody: a member who peeks and backs out would
     * otherwise burn one of the hour's dates on a screen they never used.
     *
     * @return array<string, mixed>
     */
    public function status(User $viewer): array
    {
        $this->access->assertAvailable();
        $mine = $this->openSeat($viewer);

        return $mine === null ? $this->idle($viewer) : $this->present($viewer, $mine);
    }

    /**
     * Step into the queue, or take the person already standing at the front of it.
     *
     * @return array<string, mixed>
     */
    public function queue(User $viewer, string $mode = 'speed'): array
    {
        $this->access->assertAvailable();
        $mode = in_array($mode, MateVoiceSession::MODES, true) ? $mode : 'speed';
        $mine = $this->openSeat($viewer);

        if ($mine !== null) {
            return $this->present($viewer, $mine);
        }

        $terms = $this->access->terms()['voice'];
        $this->access->reserve($viewer, 'voice', $terms['limit'], $terms['window'], 'You have used this hour\'s voice dates.');

        $waiting = MateVoiceSession::query()
            ->where('status', 'waiting')
            ->where('mode', $mode)
            ->where('initiator_user_id', '!=', $viewer->id)
            ->where(function ($query) use ($viewer): void {
                $query->whereNull('responder_user_id')->orWhere('responder_user_id', $viewer->id);
            })
            ->oldest('id')
            ->get()
            ->first(fn (MateVoiceSession $session): bool => $this->pairable($viewer, (int) $session->initiator_user_id));

        if ($waiting === null) {
            $session = MateVoiceSession::query()->create([
                'initiator_user_id' => $viewer->id,
                'mode' => $mode,
                'status' => 'waiting',
                'seconds_limit' => max(15, (int) config('atutu.mate.voice_seconds', 120)),
            ]);

            return $this->present($viewer, $session);
        }

        return DB::transaction(function () use ($viewer, $waiting, $mode): array {
            $claimed = MateVoiceSession::query()
                ->where('id', $waiting->id)
                ->where('status', 'waiting')
                ->lockForUpdate()
                ->first();

            if ($claimed === null) {
                // Somebody else took this seat a moment ago; stand in line instead of double-booking.
                $fresh = MateVoiceSession::query()->create([
                    'initiator_user_id' => $viewer->id,
                    'mode' => $mode,
                    'status' => 'waiting',
                    'seconds_limit' => max(15, (int) config('atutu.mate.voice_seconds', 120)),
                ]);

                return $this->present($viewer, $fresh);
            }

            $claimed->forceFill([
                'responder_user_id' => $viewer->id,
                'status' => 'claimed',
                'claimed_at' => now(),
            ])->save();

            return $this->present($viewer, $claimed);
        });
    }

    /**
     * Both sides have heard the intros; start the clock.
     *
     * @return array<string, mixed>
     */
    public function begin(User $viewer, int $sessionId): array
    {
        $this->access->assertAvailable();
        $session = $this->find($viewer, $sessionId);

        if ($session->status === 'live') {
            return $this->present($viewer, $session);
        }

        if ($session->status !== 'claimed') {
            throw ValidationException::withMessages(['session' => ['That call is not ready to start.']]);
        }

        $session->forceFill(['status' => 'live', 'started_at' => now()])->save();

        return $this->present($viewer, $session);
    }

    /**
     * The timer ran out, or one of them hung up.
     *
     * @return array<string, mixed>
     */
    public function end(User $viewer, int $sessionId, string $reason = 'timer'): array
    {
        $this->access->assertAvailable();
        $session = $this->find($viewer, $sessionId);

        if (in_array($session->status, ['ended', 'expired', 'cancelled'], true)) {
            return $this->present($viewer, $session);
        }

        $used = $session->started_at === null
            ? 0
            : (int) min((int) $session->seconds_limit, abs(now()->diffInSeconds($session->started_at, false)));

        $session->forceFill([
            'status' => 'ended',
            'ended_at' => now(),
            'seconds_used' => $used,
            'end_reason' => in_array($reason, MateVoiceSession::END_REASONS, true) ? $reason : 'hang_up',
        ])->save();

        return $this->present($viewer, $session);
    }

    /**
     * Keep this person. Two yeses open a thread and a match row.
     *
     * @return array<string, mixed>
     */
    public function keep(User $viewer, int $sessionId): array
    {
        $this->access->assertAvailable();
        $session = $this->find($viewer, $sessionId);
        $peer = $session->peerId($viewer->id);

        if ($peer === null) {
            throw ValidationException::withMessages(['session' => ['There was nobody on that call.']]);
        }

        $target = User::query()->find($peer);

        if ($target === null) {
            throw ValidationException::withMessages(['session' => ['That member has gone.']]);
        }

        MateSwipe::query()->updateOrCreate(
            ['from_user_id' => $viewer->id, 'to_user_id' => $peer, 'deck' => 'voice'],
            ['action' => 'like'],
        );

        if (! MateSwipe::hasLiked($peer, $viewer->id, 'voice')) {
            return ['matched' => false, 'waiting' => true, 'peer_handle' => MateProfile::forUser($peer)->handle];
        }

        $pair = MateMatch::pairKey($viewer->id, $peer);
        $match = MateMatch::query()->where('pair_key', $pair)->first();

        if ($match === null) {
            $match = MateMatch::query()->create([
                'lower_user_id' => min($viewer->id, $peer),
                'higher_user_id' => max($viewer->id, $peer),
                'pair_key' => $pair,
                'source' => 'voice',
            ]);
        }

        if ($match->conversation_id === null) {
            $conversation = $this->threads->open(
                $viewer,
                $target,
                'You kept each other after a Mate voice date.',
            );

            if ($conversation !== null) {
                $match->forceFill(['conversation_id' => $conversation->id])->save();
            }
        }

        foreach ([$viewer->id, $peer] as $id) {
            MateProfile::query()->where('user_id', $id)->increment('matches_count');
        }

        event(new MateMatched($match, $viewer->id));

        $session->forceFill(['conversation_id' => $match->conversation_id])->save();

        return [
            'matched' => true,
            'match_id' => (int) $match->id,
            'conversation_id' => $match->conversation_id === null ? null : (int) $match->conversation_id,
            'peer_handle' => MateProfile::forUser($peer)->handle,
        ];
    }

    /**
     * Abandon a seat in the queue.
     */
    public function cancel(User $viewer, int $sessionId): void
    {
        $session = $this->find($viewer, $sessionId);

        if ($session->isOpen()) {
            $session->forceFill(['status' => 'cancelled', 'ended_at' => now(), 'end_reason' => 'left'])->save();
        }
    }

    /**
     * Rows left `waiting` by an app that was closed mid-queue.
     */
    public function expireStale(): int
    {
        $stale = MateVoiceSession::query()
            ->whereIn('status', ['waiting', 'claimed'])
            ->where('created_at', '<', now()->subMinutes(max(1, (int) config('atutu.mate.queue_ttl_minutes', 5))))
            ->get();

        foreach ($stale as $session) {
            $session->forceFill(['status' => 'expired', 'ended_at' => now(), 'end_reason' => 'no_answer'])->save();
        }

        $running = MateVoiceSession::query()
            ->where('status', 'live')
            ->where('started_at', '<', now()->subSeconds(max(30, (int) config('atutu.mate.voice_seconds', 120)) * 3))
            ->get();

        foreach ($running as $session) {
            $session->forceFill([
                'status' => 'ended',
                'ended_at' => now(),
                'seconds_used' => (int) $session->seconds_limit,
                'end_reason' => 'timer',
            ])->save();
        }

        return $stale->count() + $running->count();
    }

    /**
     * The date this member is still inside, if any.
     */
    private function openSeat(User $viewer): ?MateVoiceSession
    {
        return MateVoiceSession::query()
            ->where(fn ($query) => $query->where('initiator_user_id', $viewer->id)->orWhere('responder_user_id', $viewer->id))
            ->whereIn('status', ['waiting', 'claimed', 'live'])
            ->latest('id')
            ->first();
    }

    /**
     * The same shape as `present()` with nobody in it, so a client reads one key either way.
     *
     * @return array<string, mixed>
     */
    private function idle(User $viewer): array
    {
        return [
            'session' => null,
            'me' => MateProfile::forUser($viewer->id)->toStrangerCard(true),
            'queue_length' => MateVoiceSession::query()->where('status', 'waiting')->count(),
            'peer_user_id' => null,
            'can_keep' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function present(User $viewer, MateVoiceSession $session): array
    {
        $peerId = $session->peerId($viewer->id);
        $peer = $peerId === null ? null : MateProfile::query()->where('user_id', $peerId)->first();
        $mine = MateProfile::forUser($viewer->id);

        // The peer's account id is only useful once a voice date is actually live: before that the
        // screen is anonymous, and leaking an id into a waiting payload would let a client call
        // anybody in the queue directly.
        $revealed = in_array($session->status, ['live', 'ended'], true);

        return [
            'session' => $session->toClient($viewer->id, $peer),
            'me' => $mine->toStrangerCard(true),
            'queue_length' => MateVoiceSession::query()->where('status', 'waiting')->count(),
            'peer_user_id' => $revealed ? $peerId : null,
            'can_keep' => in_array($session->status, ['live', 'ended'], true),
        ];
    }

    private function pairable(User $viewer, int $otherId): bool
    {
        if ($otherId === $viewer->id) {
            return false;
        }

        $target = User::query()->find($otherId);

        return $target !== null && $this->access->maySee($viewer, $target);
    }

    private function find(User $viewer, int $sessionId): MateVoiceSession
    {
        $session = MateVoiceSession::query()
            ->where('id', $sessionId)
            ->where(fn ($query) => $query->where('initiator_user_id', $viewer->id)->orWhere('responder_user_id', $viewer->id))
            ->first();

        if ($session === null) {
            abort(404, 'No such voice date.');
        }

        return $session;
    }
}
