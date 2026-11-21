<?php

namespace App\Modules\Wallet\Services;

use App\Modules\Chat\Events\MessageSent;
use App\Modules\Chat\Events\MessageUpdated;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\Message;
use App\Modules\Chat\Services\SpecialMessageService;
use App\Modules\Shared\Http\Concerns\BroadcastsSafely;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\RedPacket;
use App\Modules\Wallet\Models\RedPacketClaim;
use App\Modules\Wallet\Models\WalletTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RedPacketService
{
    use BroadcastsSafely;

    /**
     * Ambiguous characters (0/O, 1/I) are left out so a share code is easy to
     * read aloud or type from a screenshot.
     */
    private const SHARE_CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private const SHARE_CODE_LENGTH = 8;

    public function __construct(
        private readonly WalletService $wallets,
        private readonly SpecialMessageService $messages,
    ) {}

    public function create(
        User $sender,
        Conversation $conversation,
        int $totalAmount,
        int $count,
        ?string $greeting = null,
        string $type = RedPacket::TYPE_LUCKY,
    ): RedPacket {
        if (! $conversation->participants()->whereKey($sender->id)->exists()) {
            abort(403, 'You are not a participant of this conversation.');
        }

        $this->assertTerms($totalAmount, $count, $type);
        $greeting = $this->normalizeGreeting($greeting);
        $message = null;

        $redPacket = DB::transaction(function () use (
            $sender,
            $conversation,
            $totalAmount,
            $count,
            $greeting,
            $type,
            &$message,
        ): RedPacket {
            $redPacket = RedPacket::query()->create([
                'number' => $this->number(),
                'sender_id' => $sender->id,
                'conversation_id' => $conversation->id,
                'type' => $type,
                'total_amount' => $totalAmount,
                'total_count' => $count,
                'remaining_amount' => $totalAmount,
                'remaining_count' => $count,
                'greeting' => $greeting,
                'status' => RedPacket::STATUS_ACTIVE,
                'expires_at' => now()->addHours($this->expiryHours()),
            ]);

            $this->wallets->debit(
                $sender,
                $totalAmount,
                WalletTransaction::REASON_RED_PACKET_OUT,
                $redPacket,
                'Red packet: '.$greeting,
                ['count' => $count],
            );

            $message = $this->messages->create(
                $conversation,
                $sender,
                'red_packet',
                $greeting,
                $redPacket,
            );

            $redPacket->forceFill(['message_id' => $message->id])->save();

            return $redPacket->refresh();
        });

        if ($message !== null) {
            $this->broadcastSafely(new MessageSent($message));
        }

        return $redPacket->load(['sender', 'message.reference']);
    }

    /**
     * Creates a packet that is not attached to a chat. The returned share code
     * is the only thing the sender needs to hand out; anyone signed in who
     * knows it can open a share.
     */
    public function createShareable(
        User $sender,
        int $totalAmount,
        int $count,
        ?string $greeting = null,
        string $type = RedPacket::TYPE_LUCKY,
    ): RedPacket {
        $this->assertTerms($totalAmount, $count, $type);
        $greeting = $this->normalizeGreeting($greeting);

        $redPacket = DB::transaction(function () use (
            $sender,
            $totalAmount,
            $count,
            $greeting,
            $type,
        ): RedPacket {
            $redPacket = RedPacket::query()->create([
                'number' => $this->number(),
                'share_code' => $this->shareCode(),
                'sender_id' => $sender->id,
                'conversation_id' => null,
                'type' => $type,
                'total_amount' => $totalAmount,
                'total_count' => $count,
                'remaining_amount' => $totalAmount,
                'remaining_count' => $count,
                'greeting' => $greeting,
                'status' => RedPacket::STATUS_ACTIVE,
                'expires_at' => now()->addHours($this->expiryHours()),
            ]);

            $this->wallets->debit(
                $sender,
                $totalAmount,
                WalletTransaction::REASON_RED_PACKET_OUT,
                $redPacket,
                'Red packet: '.$greeting,
                ['count' => $count],
            );

            return $redPacket->refresh();
        });

        return $redPacket->load('sender');
    }

    public function findByCode(string $code): RedPacket
    {
        $packet = RedPacket::query()
            ->where('share_code', Str::upper(trim($code)))
            ->first();

        abort_if($packet === null, 404, 'Red packet not found.');

        return $this->expireIfNeeded($packet->load('sender'));
    }

    /**
     * @return array{claim: RedPacketClaim, packet: RedPacket}
     */
    public function claim(User $user, RedPacket $redPacket): array
    {
        $message = null;

        $result = DB::transaction(function () use ($user, $redPacket, &$message): array {
            /** @var RedPacket $locked */
            $locked = RedPacket::query()->whereKey($redPacket->id)->lockForUpdate()->firstOrFail();

            if ($locked->conversation_id !== null
                && ! $locked->conversation->participants()->whereKey($user->id)->exists()) {
                abort(403, 'You are not a participant of this conversation.');
            }

            if ($locked->sender_id === $user->id) {
                throw ValidationException::withMessages([
                    'red_packet' => ['You cannot open your own red packet.'],
                ]);
            }

            // Settle an expired packet before answering so the sender's refund
            // and the packet state are consistent even for previous claimers.
            $expiredNow = false;

            if ($locked->isActive() && $locked->isExpired()) {
                $this->expireLocked($locked);
                $expiredNow = true;
            }

            $existing = $locked->claims()->where('user_id', $user->id)->first();

            if ($existing !== null) {
                return ['claim' => $existing, 'packet' => $locked, 'error' => null];
            }

            if ($expiredNow) {
                return ['claim' => null, 'packet' => $locked, 'error' => 'expired'];
            }

            if (! $locked->isActive() || $locked->remaining_count < 1 || $locked->remaining_amount < 1) {
                return [
                    'claim' => null,
                    'packet' => $locked,
                    'error' => $locked->status === RedPacket::STATUS_EXPIRED ? 'expired' : 'closed',
                ];
            }

            $amount = $this->claimAmount($locked);

            /** @var RedPacketClaim $claim */
            $claim = $locked->claims()->create([
                'user_id' => $user->id,
                'amount' => $amount,
            ]);

            $locked->remaining_amount -= $amount;
            $locked->remaining_count -= 1;
            $locked->status = $locked->remaining_count <= 0
                ? RedPacket::STATUS_FINISHED
                : RedPacket::STATUS_ACTIVE;
            $locked->save();

            $this->wallets->credit(
                $user,
                $amount,
                WalletTransaction::REASON_RED_PACKET_IN,
                $locked,
                'Red packet: '.$locked->greeting,
                ['sender_id' => $locked->sender_id],
            );

            $message = $this->freshMessage($locked);

            return ['claim' => $claim, 'packet' => $locked, 'error' => null];
        });

        if ($result['error'] === 'expired') {
            throw ValidationException::withMessages([
                'red_packet' => ['This red packet has expired.'],
            ]);
        }

        if ($result['error'] === 'closed') {
            throw ValidationException::withMessages([
                'red_packet' => ['This red packet has already been finished.'],
            ]);
        }

        if ($message !== null) {
            $this->broadcastSafely(new MessageUpdated($message));
        }

        return [
            'claim' => $result['claim'],
            'packet' => $result['packet']->load('claims'),
        ];
    }

    public function expireIfNeeded(RedPacket $redPacket): RedPacket
    {
        if (! $redPacket->isActive() || ! $redPacket->isExpired()) {
            return $redPacket;
        }

        $message = DB::transaction(function () use ($redPacket): ?Message {
            /** @var RedPacket|null $locked */
            $locked = RedPacket::query()->whereKey($redPacket->id)->lockForUpdate()->first();

            if ($locked === null || ! $locked->isActive() || ! $locked->isExpired()) {
                return null;
            }

            $this->expireLocked($locked);

            return $this->freshMessage($locked);
        });

        if ($message !== null) {
            $this->broadcastSafely(new MessageUpdated($message));
        }

        return $redPacket->refresh();
    }

    public function expireDue(): int
    {
        $expired = 0;

        RedPacket::query()
            ->where('status', RedPacket::STATUS_ACTIVE)
            ->where('expires_at', '<=', now())
            ->orderBy('id')
            ->chunkById(100, function ($packets) use (&$expired): void {
                foreach ($packets as $packet) {
                    $updated = $this->expireIfNeeded($packet);

                    if ($updated->status === RedPacket::STATUS_EXPIRED) {
                        $expired++;
                    }
                }
            });

        return $expired;
    }

    /**
     * Refunds every still-open packet before a conversation is removed so the
     * escrowed remainder never disappears with the chat's cascade delete.
     */
    public function settleForConversation(Conversation $conversation): void
    {
        RedPacket::query()
            ->where('conversation_id', $conversation->id)
            ->where('status', RedPacket::STATUS_ACTIVE)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->each(fn (RedPacket $packet) => $this->expireLocked($packet));
    }

    private function expireLocked(RedPacket $packet): void
    {
        if ($packet->remaining_amount > 0) {
            $this->wallets->credit(
                $packet->sender,
                $packet->remaining_amount,
                WalletTransaction::REASON_RED_PACKET_REFUND,
                $packet,
                'Unclaimed red packet returned',
            );
        }

        $packet->forceFill([
            'status' => RedPacket::STATUS_EXPIRED,
            'remaining_amount' => 0,
            'remaining_count' => 0,
        ])->save();
    }

    private function claimAmount(RedPacket $packet): int
    {
        $remaining = $packet->remaining_amount;
        $count = $packet->remaining_count;

        if ($count <= 1) {
            return $remaining;
        }

        if ($packet->type === RedPacket::TYPE_EQUAL) {
            $base = intdiv($packet->total_amount, $packet->total_count);
            $claimed = $packet->total_count - $count;
            $remainder = $packet->total_amount % $packet->total_count;

            return $base + ($claimed < $remainder ? 1 : 0);
        }

        $averageTwice = intdiv($remaining * 2, $count);
        $amount = random_int(1, max(1, $averageTwice));
        $maximum = $remaining - ($count - 1);

        return min($amount, $maximum);
    }

    private function freshMessage(RedPacket $packet): ?Message
    {
        if ($packet->message_id === null) {
            return null;
        }

        return Message::query()
            ->with(['sender', 'reactions', 'replyTo.sender', 'reference'])
            ->find($packet->message_id);
    }

    private function assertTerms(int $totalAmount, int $count, string $type): void
    {
        $minimum = max(1, (int) config('atutu.wallet.red_packet_min', 100));
        $maximum = max($minimum, (int) config('atutu.wallet.red_packet_max', 5000000));
        $maxCount = max(1, (int) config('atutu.wallet.red_packet_max_count', 100));

        if ($totalAmount < $minimum || $totalAmount > $maximum) {
            throw ValidationException::withMessages([
                'total_amount' => ["Red packet amount must be between {$minimum} and {$maximum}."],
            ]);
        }

        if ($count < 1 || $count > $maxCount) {
            throw ValidationException::withMessages([
                'count' => ["Choose between 1 and {$maxCount} red packets."],
            ]);
        }

        if ($count > $totalAmount) {
            throw ValidationException::withMessages([
                'count' => ['Each red packet needs at least 1 '.(string) config('atutu.wallet.currency', 'ATT').'.'],
            ]);
        }

        if (! in_array($type, [RedPacket::TYPE_LUCKY, RedPacket::TYPE_EQUAL], true)) {
            throw ValidationException::withMessages([
                'type' => ['Choose a lucky or equal red packet.'],
            ]);
        }
    }

    private function normalizeGreeting(?string $greeting): string
    {
        $greeting = trim((string) $greeting);

        return $greeting === '' ? 'Best wishes' : Str::limit($greeting, 50, '');
    }

    private function shareCode(): string
    {
        $alphabet = self::SHARE_CODE_ALPHABET;
        $lastIndex = strlen($alphabet) - 1;

        do {
            $code = '';

            for ($index = 0; $index < self::SHARE_CODE_LENGTH; $index++) {
                $code .= $alphabet[random_int(0, $lastIndex)];
            }
        } while (RedPacket::query()->where('share_code', $code)->exists());

        return $code;
    }

    private function expiryHours(): int
    {
        return max(1, (int) config('atutu.wallet.red_packet_expiry_hours', 24));
    }

    private function number(): string
    {
        return 'R'.now()->format('ymd').strtoupper(Str::random(10));
    }
}
