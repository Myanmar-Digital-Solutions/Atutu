<?php

namespace App\Modules\Mate\Support;

use App\Modules\Mate\Events\MateRoomTick;
use App\Modules\Mate\Models\MateProfile;
use App\Modules\Mate\Models\MateRoom;
use App\Modules\Mate\Models\MateRoomMember;
use App\Modules\Mate\Models\MateRoomMessage;
use App\Modules\Users\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Party chat: a topic, a few microphones, everyone else listening.
 *
 * Seats are the interesting part. A room has a capacity, only `owner`/`host`/`speaker` rows hold a
 * microphone, and everyone else is a listener who can be raised by an host. Keeping one row per
 * person per room, with `left_at` instead of a delete, is what makes "raise your hand" and "who was
 * here when that happened" the same query.
 */
final class MateRooms
{
    public function __construct(
        private readonly MateAccess $access,
        private readonly MateRoomLog $log,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function browse(User $viewer, int $limit = 20): array
    {
        return MateRoom::query()
            ->with('ownerProfile:id,user_id,handle,avatar_seed,vip_expires_at')
            ->where('is_open', true)
            ->where('visibility', 'public')
            ->orderByDesc('last_active_at')
            ->orderByDesc('id')
            ->limit(max(1, min(50, $limit)))
            ->get()
            ->map(fn (MateRoom $room): array => $room->toCard($viewer->id) + [
                'is_joined' => $room->members()->where('user_id', $viewer->id)->whereNull('left_at')->exists(),
            ])
            ->all();
    }

    /**
     * @param  array{title: string, topic?: ?string, capacity?: int, visibility?: string, tags?: list<string>, cover?: ?\Illuminate\Http\UploadedFile}  $data
     * @return array<string, mixed>
     */
    public function create(User $owner, array $data): array
    {
        $this->access->assertAvailable();
        $terms = $this->access->terms()['rooms'];
        $this->access->reserve($owner, 'room', $terms['limit'], $terms['window'], 'You have opened enough rooms today.');

        $title = trim((string) ($data['title'] ?? ''));

        if ($title === '') {
            throw ValidationException::withMessages(['title' => ['A room needs a name.']]);
        }

        $capacity = (int) ($data['capacity'] ?? 8);

        if ($capacity < 2 || $capacity > (int) config('atutu.mate.room_capacity_max', 12)) {
            throw ValidationException::withMessages(['capacity' => ['A room seats between 2 and 12 speakers.']]);
        }

        $mine = MateRoom::query()->where('owner_user_id', $owner->id)->where('is_open', true)->exists();

        if ($mine && ! MateProfile::forUser($owner->id)->isVip()) {
            throw ValidationException::withMessages([
                'room' => ['You already host an open room. VIP members can host more than one.'],
            ]);
        }

        $cover = $data['cover'] ?? null;

        $room = MateRoom::query()->create([
            'owner_user_id' => $owner->id,
            'title' => mb_substr($title, 0, 80),
            'cover_path' => $cover instanceof UploadedFile ? MateMedia::putImage($cover, (int) $owner->id) : null,
            'topic' => $this->access->moderate($data['topic'] ?? null) === null
                ? null
                : mb_substr((string) $data['topic'], 0, 140),
            'capacity' => $capacity,
            'is_open' => true,
            'visibility' => in_array($data['visibility'] ?? 'public', MateRoom::VISIBILITY, true)
                ? (string) ($data['visibility'] ?? 'public')
                : 'public',
            'tags' => array_slice(array_values(array_filter(array_map(
                static fn ($tag): string => mb_substr(trim((string) $tag), 0, 20),
                (array) ($data['tags'] ?? []),
            ), static fn (string $tag): bool => $tag !== '')), 0, 5),
            'last_active_at' => now(),
        ]);

        MateRoomMember::query()->create([
            'room_id' => $room->id,
            'user_id' => $owner->id,
            'role' => 'owner',
            'mic_state' => 'on',
            'joined_at' => now(),
        ]);

        $this->log->record($room, null, 'system', $room->title.' is open.', null, false);

        return $this->show($owner, $room);
    }

    /**
     * @return array<string, mixed>
     */
    public function show(User $viewer, MateRoom $room): array
    {
        $canModerate = $room->mayManage($viewer->id);
        $membership = $room->members()->whereNull('left_at')->orderBy('id')->get();

        return $room->toCard($viewer->id) + [
            'me' => $membership->firstWhere('user_id', $viewer->id)?->toClient($canModerate),
            'members' => $membership->map(fn (MateRoomMember $seat): array => $seat->toClient($canModerate))->values()->all(),
            'seats_left' => $room->seatsLeft(),
            'can_moderate' => $canModerate,
            'messages' => $room->messages()->with('profile:id,user_id,handle,avatar_seed')
                ->orderByDesc('id')->limit(40)->get()->reverse()
                ->map(fn (MateRoomMessage $line): array => $line->toClient())->values()->all(),
            'terms' => $this->access->terms(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function join(User $viewer, MateRoom $room, string $role = 'listener'): array
    {
        $this->access->assertAvailable();

        if (! $room->isOpen()) {
            throw ValidationException::withMessages(['room' => ['That room has closed.']]);
        }

        $seat = $this->seatFor($room, $viewer);

        if ($seat !== null && $seat->left_at === null) {
            return $this->show($viewer, $room);
        }

        if ($role === 'speaker' && $room->seatsLeft() <= 0) {
            throw ValidationException::withMessages(['room' => ['Every microphone is taken.']]);
        }

        if ($seat !== null) {
            $seat->forceFill([
                'left_at' => null,
                'joined_at' => now(),
                'role' => $role === 'speaker' && $room->seatsLeft() > 0 ? 'speaker' : 'listener',
                'mic_state' => 'off',
            ])->save();
        } else {
            MateRoomMember::query()->create([
                'room_id' => $room->id,
                'user_id' => $viewer->id,
                'role' => $role === 'speaker' && $room->seatsLeft() > 0 ? 'speaker' : 'listener',
                'mic_state' => 'off',
                'joined_at' => now(),
            ]);
        }

        $handle = MateProfile::forUser($viewer->id)->handle;
        $this->log->record($room, $viewer->id, 'join', $handle.' joined.');
        $this->refreshPeak($room);

        return $this->show($viewer, $room);
    }

    public function leave(User $viewer, MateRoom $room): void
    {
        $seat = $this->seatFor($room, $viewer);

        if ($seat === null || $seat->left_at !== null) {
            return;
        }

        // An owner who walks out leaves nobody holding an empty stage: the room closes with them
        // rather than becoming a room nobody can moderate.
        if ($seat->role === 'owner') {
            $this->close($viewer, $room);

            return;
        }

        $seat->forceFill(['left_at' => now(), 'mic_state' => 'off'])->save();
        $this->log->record($room, $viewer->id, 'leave', MateProfile::forUser($viewer->id)->handle.' left.');
    }

    /**
     * @return array<string, mixed>
     */
    public function setMic(User $viewer, MateRoom $room, string $state): array
    {
        $this->access->assertAvailable();

        if (! in_array($state, MateRoom::MIC_STATES, true)) {
            throw ValidationException::withMessages(['mic' => ['Unknown microphone state.']]);
        }

        $seat = $this->seatFor($room, $viewer);

        if ($seat === null || $seat->left_at !== null) {
            throw ValidationException::withMessages(['room' => ['You are not in that room.']]);
        }

        if ($state === 'on' && ! in_array($seat->role, ['owner', 'host', 'speaker'], true)) {
            throw ValidationException::withMessages(['mic' => ['Ask the host for a microphone.']]);
        }

        $seat->forceFill(['mic_state' => $state])->save();
        $this->log->record($room, $viewer->id, 'system', MateProfile::forUser($viewer->id)->handle.($state === 'on' ? ' is speaking.' : ' put the microphone down.'));

        return $this->show($viewer, $room);
    }

    /**
     * Raise a listener to a microphone, or put a speaker back in the seats.
     *
     * @return array<string, mixed>
     */
    public function setRole(User $moderator, MateRoom $room, int $targetId, string $role): array
    {
        $this->access->assertAvailable();

        if (! $room->mayManage($moderator->id)) {
            abort(403, 'Only the host can move people between seats.');
        }

        if (! in_array($role, ['host', 'speaker', 'listener'], true)) {
            throw ValidationException::withMessages(['role' => ['That is not a seat.']]);
        }

        $seat = $room->members()->where('user_id', $targetId)->whereNull('left_at')->first();

        if ($seat === null) {
            throw ValidationException::withMessages(['user' => ['That member is not in the room.']]);
        }

        if ($seat->role === 'owner') {
            throw ValidationException::withMessages(['role' => ['The owner keeps their own seat.']]);
        }

        if ($role !== 'listener' && $room->seatsLeft() <= 0 && ! in_array($seat->role, ['owner', 'host', 'speaker'], true)) {
            throw ValidationException::withMessages(['role' => ['Every microphone is taken.']]);
        }

        $seat->forceFill([
            'role' => $role,
            'mic_state' => in_array($role, ['host', 'speaker'], true) ? 'off' : 'off',
        ])->save();

        $this->log->record(
            $room,
            $moderator->id,
            'system',
            MateProfile::forUser($targetId)->handle.($role === 'listener' ? ' is listening now.' : ' has a microphone.'),
        );

        return $this->show($moderator, $room);
    }

    /**
     * @return array<string, mixed>
     */
    public function say(User $viewer, MateRoom $room, string $body): array
    {
        $this->access->assertAvailable();
        $terms = $this->access->terms()['messages'];
        $this->access->reserve($viewer, 'room-chat', $terms['limit'], $terms['window'], 'Slow down — the room cannot read that fast.');

        $seat = $this->seatFor($room, $viewer);

        if ($seat === null || $seat->left_at !== null) {
            throw ValidationException::withMessages(['room' => ['Join the room first.']]);
        }

        $text = $this->access->moderate($body);

        if ($text === null || $text === '') {
            throw ValidationException::withMessages(['body' => ['Say something.']]);
        }

        $this->log->record($room, $viewer->id, 'chat', mb_substr($text, 0, 500));

        return ['ok' => true];
    }

    public function close(User $viewer, MateRoom $room): void
    {
        if (! $room->mayManage($viewer->id)) {
            abort(403, 'Only the host can close a room.');
        }

        DB::transaction(function () use ($room, $viewer): void {
            MateRoom::query()->where('id', $room->id)->update(['is_open' => false, 'last_active_at' => now()]);
            $room->members()->whereNull('left_at')->update(['left_at' => now(), 'mic_state' => 'off']);
            $this->log->record($room->fresh(), null, 'system', 'The host closed the room.', null, false);
            MateRoomTick::dispatch($room->fresh(), 'closed', ['by' => MateProfile::forUser($viewer->id)->handle]);
        });
    }

    /**
     * The rooms this member still has open, as cards, for the tile's "rooms you host" rail.
     *
     * @return list<array<string, mixed>>
     */
    public function openFor(User $viewer): array
    {
        return MateRoom::query()
            ->with('ownerProfile:id,user_id,handle,avatar_seed,vip_expires_at')
            ->where('is_open', true)
            ->where('owner_user_id', $viewer->id)
            ->orderByDesc('last_active_at')
            ->orderByDesc('id')
            ->limit(6)
            ->get()
            ->map(fn (MateRoom $room): array => $room->toCard($viewer->id))
            ->all();
    }

    private function seatFor(MateRoom $room, User $viewer): ?MateRoomMember
    {
        return $room->members()->where('user_id', $viewer->id)->first();
    }

    private function refreshPeak(MateRoom $room): void
    {
        $listeners = $room->listenerCount();

        if ($listeners > (int) $room->peak_listeners) {
            MateRoom::query()->where('id', $room->id)->update(['peak_listeners' => $listeners]);
        }
    }
}
