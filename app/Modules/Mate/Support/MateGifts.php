<?php

namespace App\Modules\Mate\Support;

use App\Modules\Mate\Models\MateGift;
use App\Modules\Mate\Models\MateGiftSend;
use App\Modules\Mate\Models\MatePost;
use App\Modules\Mate\Models\MateProfile;
use App\Modules\Mate\Models\MateRoom;
use App\Modules\Mate\Models\MateWallet;
use App\Modules\Mate\Models\MateWalletEntry;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sending a gift, which is the whole economy of a party room.
 *
 * A send does three things in one transaction: the diamonds leave the sender, most of them arrive
 * with the receiver, and one line appears in the room's scroll. If any of the three fails the
 * send did not happen — a gift that cost diamonds but made no noise is the fastest way to lose a
 * member's trust in a paid feature.
 *
 * The receiver is credited 80% of the price, not 100%. The gap is what pays for the free daily
 * handful, and stating it as a number in the response is what keeps it from looking like a tax.
 */
final class MateGifts
{
    public const RECEIVER_SHARE = 80;

    public function __construct(
        private readonly MateDiamonds $diamonds,
        private readonly MateAccess $access,
        private readonly MateRoomLog $log,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function catalogue(User $user): array
    {
        $profile = MateProfile::forUser($user->id);
        $balance = (int) MateWallet::forUser($user->id)->diamonds;

        return MateGift::query()
            ->where('is_active', true)
            ->orderBy('sort')
            ->orderBy('diamonds')
            ->get()
            ->map(fn (MateGift $gift): array => $gift->toClient() + [
                'locked' => $gift->vip_only && ! $profile->isVip(),
                'affordable' => $balance >= (int) $gift->diamonds,
            ])
            ->all();
    }

    /**
     * @param  array{receiver_id: int, gift_id?: int|null, code?: string|null, message?: ?string,
     *               room_id?: int|null, post_id?: int|null, match_id?: int|null}  $data
     * @return array<string, mixed>
     */
    public function send(User $sender, array $data): array
    {
        $this->access->assertAvailable();

        $gift = $this->gift($data);
        $receiver = User::query()->find((int) ($data['receiver_id'] ?? 0));

        if ($receiver === null || $receiver->is($sender) || $receiver->isDeactivated()) {
            throw ValidationException::withMessages(['receiver' => ['That member cannot receive a gift.']]);
        }

        if (! $this->access->maySee($sender, $receiver)) {
            throw ValidationException::withMessages(['receiver' => ['You cannot reach that member.']]);
        }

        $profile = MateProfile::forUser($sender->id);

        if ($gift->vip_only && ! $profile->isVip()) {
            throw ValidationException::withMessages(['gift' => ['That gift is for VIP members.']]);
        }

        $where = $this->place($receiver, $data);
        $message = $this->access->moderate($data['message'] ?? null);

        $send = DB::transaction(function () use ($sender, $receiver, $gift, $message, $where): MateGiftSend {
            $entry = $this->diamonds->spend(
                $sender,
                (int) $gift->diamonds,
                MateWalletEntry::REASON_GIFT,
                'Gift: '.$gift->name,
                $gift,
            );

            $send = MateGiftSend::query()->create([
                'gift_id' => $gift->id,
                'sender_user_id' => $sender->id,
                'receiver_user_id' => $receiver->id,
                'diamonds' => (int) $gift->diamonds,
                'message' => $message === null ? null : mb_substr($message, 0, 191),
                'wallet_entry_id' => $entry->id,
            ] + $where);

            $this->diamonds->award(
                (int) $receiver->id,
                max(1, intdiv((int) $gift->diamonds * self::RECEIVER_SHARE, 100)),
                MateWalletEntry::REASON_GIFT_RECEIVED,
                'Received '.$gift->name,
                $send,
            );

            MateProfile::query()->where('user_id', $receiver->id)->increment('gifts_received');

            if ($send->room_id !== null) {
                MateRoom::query()->where('id', $send->room_id)->increment('gifts_total');
            }

            if ($send->post_id !== null) {
                MatePost::query()->where('id', $send->post_id)->increment('gifts_count');
            }

            return $send;
        });

        $this->announce($send, $sender, $receiver, $gift);

        return $send->toClient((int) $sender->id) + [
            'receiver_handle' => MateProfile::forUser((int) $receiver->id)->handle,
            'receiver_earned' => max(1, intdiv((int) $gift->diamonds * self::RECEIVER_SHARE, 100)),
            'balance' => (int) MateWallet::forUser((int) $sender->id)->diamonds,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function receivedBy(User $user, int $limit = 20): array
    {
        return MateGiftSend::query()
            ->where('receiver_user_id', $user->id)
            ->with('gift:id,code,name,icon')
            ->orderByDesc('id')
            ->limit(max(1, min(100, $limit)))
            ->get()
            ->map(fn (MateGiftSend $send): array => $send->toClient((int) $user->id))
            ->all();
    }

    private function gift(array $data): MateGift
    {
        $code = $data['code'] ?? null;

        $gift = is_string($code) && $code !== ''
            ? MateGift::query()->where('code', $code)->where('is_active', true)->first()
            : MateGift::query()->find((int) ($data['gift_id'] ?? 0));

        if ($gift === null || ! $gift->is_active) {
            throw ValidationException::withMessages(['gift' => ['No such gift.']]);
        }

        return $gift;
    }

    /**
     * The one place a gift can land, resolved and authorised.
     *
     * @return array{room_id: int|null, post_id: int|null, match_id: int|null}
     */
    private function place(User $receiver, array $data): array
    {
        $roomId = (int) ($data['room_id'] ?? 0);
        $postId = (int) ($data['post_id'] ?? 0);
        $matchId = (int) ($data['match_id'] ?? 0);

        if ($roomId > 0) {
            $room = MateRoom::query()->find($roomId);

            if ($room === null || ! $room->isOpen()) {
                throw ValidationException::withMessages(['room' => ['That room is not open.']]);
            }

            return ['room_id' => $roomId, 'post_id' => null, 'match_id' => null];
        }

        if ($postId > 0) {
            $post = MatePost::query()->find($postId);

            if ($post === null || (int) $post->user_id !== (int) $receiver->id) {
                throw ValidationException::withMessages(['post' => ['That post is not this member\'s.']]);
            }

            return ['room_id' => null, 'post_id' => $postId, 'match_id' => null];
        }

        return ['room_id' => null, 'post_id' => null, 'match_id' => $matchId > 0 ? $matchId : null];
    }

    private function announce(MateGiftSend $send, User $sender, User $receiver, MateGift $gift): void
    {
        $from = MateProfile::forUser((int) $sender->id)->handle;

        try {
            $this->notifications->notify(
                $receiver,
                'mate.gift',
                'Someone sent you a '.$gift->name,
                $from.' sent you '.$gift->name.' worth '.number_format((int) $gift->diamonds).' diamonds.',
                [
                    'send_id' => (int) $send->id,
                    'gift' => $gift->code,
                    'diamonds' => (int) $gift->diamonds,
                ],
                'mate.gift.'.$send->id,
            );
        } catch (\Throwable $exception) {
            report($exception);
        }

        if ($send->room_id === null) {
            return;
        }

        $room = MateRoom::query()->find($send->room_id);

        if ($room === null) {
            return;
        }

        $this->log->record(
            $room,
            (int) $sender->id,
            'gift',
            $from.' sent '.$gift->name.($send->message !== null ? ' — '.$send->message : ''),
            (int) $send->id,
        );
    }
}
