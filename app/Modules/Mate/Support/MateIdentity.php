<?php

namespace App\Modules\Mate\Support;

use App\Modules\Mate\Models\MateAvatarItem;
use App\Modules\Mate\Models\MateAvatarOwned;
use App\Modules\Mate\Models\MateGiftSend;
use App\Modules\Mate\Models\MateMatch;
use App\Modules\Mate\Models\MatePost;
use App\Modules\Mate\Models\MatePostComment;
use App\Modules\Mate\Models\MatePostLike;
use App\Modules\Mate\Models\MateProfile;
use App\Modules\Mate\Models\MateRoom;
use App\Modules\Mate\Models\MateRoomMember;
use App\Modules\Mate\Models\MateSwipe;
use App\Modules\Mate\Models\MateVoiceSession;
use App\Modules\Mate\Models\MateWallet;
use App\Modules\Mate\Models\MateWalletEntry;
use App\Modules\Users\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The face a member shows strangers, and the hand that wipes it off.
 *
 * A handle is not a username: it exists inside Mate only, so a member can be "lantern-4b" to a
 * party room and still keep their real name out of it. That separation is why the projection lives
 * on MateProfile and every write that could break it is validated here.
 *
 * `forget()` is the other half. A social vertical that cannot be deleted cleanly is a vertical a
 * member will never trust with a voice recording.
 */
final class MateIdentity
{
    public function __construct(
        private readonly MateAccess $access,
        private readonly MateAvatar $avatar,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function show(User $viewer): array
    {
        $this->access->assertAvailable();
        $this->avatar->grantStarterKit($viewer);
        $profile = $this->access->profile($viewer);

        return $profile->toDetail() + [
            'is_new' => $profile->profile_completed_at === null,
            'avatar_ready' => (array) ($profile->avatar_equipped ?? []) !== [],
            'terms' => $this->access->terms(),
            'layers' => MateAvatarItem::LAYERS,
        ];
    }

    /**
     * @param  array{handle?: ?string, bio?: ?string, gender?: ?string, seeking?: ?string,
     *               city?: ?string, timezone?: ?string, interests?: list<string>, is_discoverable?: bool}  $data
     * @return array<string, mixed>
     */
    public function update(User $viewer, array $data): array
    {
        $this->access->assertAvailable();
        $profile = $this->access->profile($viewer);
        $payload = [];

        if (array_key_exists('handle', $data)) {
            $payload['handle'] = MateProfile::normaliseHandle($data['handle'], (int) $viewer->id);
        }

        if (array_key_exists('bio', $data)) {
            $bio = $this->access->moderate($data['bio']);
            $payload['bio'] = $bio === null ? null : mb_substr($bio, 0, 280);
        }

        if (array_key_exists('gender', $data) && in_array($data['gender'], MateProfile::GENDERS, true)) {
            $payload['gender'] = (string) $data['gender'];
        }

        if (array_key_exists('seeking', $data) && in_array($data['seeking'], MateProfile::SEEKING, true)) {
            $payload['seeking'] = (string) $data['seeking'];
        }

        if (array_key_exists('city', $data)) {
            $payload['city'] = mb_substr(trim((string) $data['city']), 0, 60) ?: null;
        }

        // The column is NOT NULL with a default, so an empty send means "leave the zone alone"
        // rather than "forget it" — a member who clears the field keeps a usable guess.
        if (filled($data['timezone'] ?? null)) {
            $payload['timezone'] = mb_substr(trim((string) $data['timezone']), 0, 64);
        }

        if (array_key_exists('interests', $data)) {
            $payload['interests'] = $this->interests((array) $data['interests']);
        }

        if (array_key_exists('is_discoverable', $data)) {
            $payload['is_discoverable'] = (bool) $data['is_discoverable'];
        }

        // The first time a member actually fills something in is the moment they joined, which is
        // what the deck uses to decide whether to push them to the top for a week.
        if ($profile->profile_completed_at === null && $payload !== []) {
            $payload['profile_completed_at'] = now();
        }

        $profile->forceFill($payload)->save();

        return $profile->toDetail();
    }

    /**
     * The recorded intro the voice game plays before the timer starts.
     *
     * @return array<string, mixed>
     */
    public function voiceIntro(User $viewer, ?UploadedFile $file, ?int $seconds): array
    {
        $this->access->assertAvailable();
        $profile = $this->access->profile($viewer);

        if ($file === null) {
            MateMedia::delete($profile->voice_intro_path);
            $profile->forceFill(['voice_intro_path' => null, 'voice_intro_seconds' => 0])->save();

            return $profile->toDetail();
        }

        $max = max(5, (int) config('atutu.mate.voice_intro_seconds_max', 15));
        $path = MateMedia::putAudio($file, (int) $viewer->id);

        if ($path === null) {
            throw ValidationException::withMessages(['voice' => ['That recording could not be stored.']]);
        }

        MateMedia::delete($profile->voice_intro_path);
        $profile->forceFill([
            'voice_intro_path' => $path,
            'voice_intro_seconds' => MateMedia::clampSeconds($seconds ?? 0, $max),
        ])->save();

        return $profile->toDetail();
    }

    /**
     * Erase this member's Mate presence: profile, wallet, deck history, posts, seats, gifts.
     *
     * Matches are deleted rather than archived because the peer's half of the pair is the reason
     * the row exists; leaving a dead half would keep showing a thread opener for a gone member.
     */
    public function forget(User $viewer): void
    {
        $this->access->assertAvailable();
        $id = (int) $viewer->id;
        $walletIds = MateWallet::query()->where('user_id', $id)->pluck('id')->all();

        $paths = [];

        // By reference because the sweep runs after the commit: a file is only abandoned once the
        // rows that named it are actually gone, and never while a rollback could still bring them back.
        DB::transaction(function () use ($viewer, $id, $walletIds, &$paths): void {
            foreach (MatePost::query()->where('user_id', $id)->get() as $post) {
                $paths[] = $post->voice_path;

                foreach ((array) ($post->media ?? []) as $item) {
                    if (isset($item['path'])) {
                        $paths[] = (string) $item['path'];
                    }
                }
            }

            $profile = MateProfile::query()->where('user_id', $id)->first();

            if ($profile !== null) {
                $paths[] = $profile->voice_intro_path;
            }

            foreach (MateRoom::query()->where('owner_user_id', $id)->get(['cover_path']) as $room) {
                $paths[] = $room->cover_path;
            }

            MatePostComment::query()->where('user_id', $id)->delete();
            MatePostLike::query()->where('user_id', $id)->delete();
            MatePost::query()->where('user_id', $id)->delete();
            MateSwipe::query()->where('from_user_id', $id)->orWhere('to_user_id', $id)->delete();
            MateMatch::query()->where('lower_user_id', $id)->orWhere('higher_user_id', $id)->delete();
            MateVoiceSession::query()->where('initiator_user_id', $id)
                ->orWhere('responder_user_id', $id)->delete();
            MateRoomMember::query()->where('user_id', $id)->delete();
            MateRoom::query()->where('owner_user_id', $id)->update(['is_open' => false]);
            MateGiftSend::query()->where('sender_user_id', $id)->orWhere('receiver_user_id', $id)->delete();
            MateAvatarOwned::query()->where('user_id', $id)->delete();

            if ($walletIds !== []) {
                MateWalletEntry::query()->whereIn('wallet_id', $walletIds)->delete();
            }

            MateWallet::query()->where('user_id', $id)->delete();
            MateProfile::query()->where('user_id', $id)->delete();

            // The room belongs to the person, not the other way round: their seats are gone, so
            // the stage is too. `mate_room_messages` follows through the cascade.
            MateRoom::query()->where('owner_user_id', $id)->delete();
        });

        foreach (array_filter($paths) as $path) {
            MateMedia::delete((string) $path);
        }
    }

    /**
     * @param  list<mixed>  $raw
     * @return list<string>
     */
    private function interests(array $raw): array
    {
        $clean = array_values(array_filter(array_map(
            static fn ($tag): string => mb_strtolower(mb_substr(trim((string) $tag), 0, 24)),
            $raw,
        ), static fn (string $tag): bool => $tag !== ''));

        return array_slice(array_values(array_unique($clean)), 0, 12);
    }
}
