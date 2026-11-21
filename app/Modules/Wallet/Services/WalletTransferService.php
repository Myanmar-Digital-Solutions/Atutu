<?php

namespace App\Modules\Wallet\Services;

use App\Modules\Chat\Events\MessageSent;
use App\Modules\Chat\Events\MessageUpdated;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\Message;
use App\Modules\Chat\Services\SpecialMessageService;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Memberships\Services\LoyaltyService;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Shared\Http\Concerns\BroadcastsSafely;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\UserPrivacyService;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Models\WalletTransfer;
use App\Modules\Wallet\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class WalletTransferService
{
    use BroadcastsSafely;

    public function __construct(
        private readonly WalletService $wallets,
        private readonly SpecialMessageService $messages,
        private readonly UserPrivacyService $privacy,
        private readonly LoyaltyService $loyalty,
        private readonly NotificationService $notifications,
    ) {}

    public function create(
        User $sender,
        User $recipient,
        int $amount,
        ?string $note = null,
        ?Conversation $conversation = null,
    ): WalletTransfer {
        $this->assertAmount($amount);
        $this->assertRecipient($sender, $recipient);

        if ($conversation !== null) {
            $participants = $conversation->participants()
                ->whereKey([$sender->id, $recipient->id])
                ->pluck('users.id')
                ->all();

            if (! in_array($sender->id, $participants, true)) {
                abort(403, 'You are not a participant of this conversation.');
            }

            if (! in_array($recipient->id, $participants, true)) {
                throw ValidationException::withMessages([
                    'recipient_id' => ['The recipient is not a participant of this conversation.'],
                ]);
            }
        }

        $note = $this->cleanNote($note);
        $message = null;

        $transfer = DB::transaction(function () use (
            $sender,
            $recipient,
            $amount,
            $note,
            $conversation,
            &$message,
        ): WalletTransfer {
            $transfer = WalletTransfer::query()->create([
                'number' => $this->number('T'),
                'kind' => WalletTransfer::KIND_TRANSFER,
                'sender_id' => $sender->id,
                'recipient_id' => $recipient->id,
                'amount' => $amount,
                'note' => $note,
                'status' => WalletTransfer::STATUS_PENDING,
                'conversation_id' => $conversation?->id,
                'expires_at' => now()->addHours($this->expiryHours()),
            ]);

            $this->wallets->debit(
                $sender,
                $amount,
                WalletTransaction::REASON_TRANSFER_OUT,
                $transfer,
                $note ?? 'Transfer',
                ['recipient_id' => $recipient->id],
            );

            if ($conversation !== null) {
                $message = $this->messages->create(
                    $conversation,
                    $sender,
                    'transfer',
                    $note ?? 'Transfer',
                    $transfer,
                );

                $transfer->forceFill(['message_id' => $message->id])->save();
            }

            return $transfer->refresh();
        });

        if ($message !== null) {
            $this->broadcastSafely(new MessageSent($message));
        }

        $this->notifications->notify(
            $recipient,
            'wallet.transfer_received',
            'Money received',
            $sender->displayName().' sent you '.Money::format($amount, (string) config('atutu.wallet.currency', 'ATT')).'.',
            [
                'transfer_id' => $transfer->id,
                'amount' => $amount,
                'status' => $transfer->status,
            ],
        );

        return $transfer->load(['sender', 'recipient', 'message.reference']);
    }

    public function accept(User $recipient, WalletTransfer $transfer): WalletTransfer
    {
        if ($transfer->recipient_id !== $recipient->id) {
            abort(403, 'This transfer was sent to someone else.');
        }

        $message = null;

        $result = DB::transaction(function () use ($recipient, $transfer, &$message): array {
            /** @var WalletTransfer $locked */
            $locked = WalletTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();

            if ($locked->isPending() && $locked->isExpired()) {
                $this->expireLocked($locked);

                return ['transfer' => $locked, 'error' => 'expired'];
            }

            if (! $locked->isPending()) {
                return ['transfer' => $locked, 'error' => 'closed'];
            }

            $this->wallets->credit(
                $recipient,
                $locked->amount,
                WalletTransaction::REASON_TRANSFER_IN,
                $locked,
                $locked->note ?? 'Transfer received',
                ['sender_id' => $locked->sender_id],
            );

            $locked->forceFill([
                'status' => WalletTransfer::STATUS_ACCEPTED,
                'accepted_at' => now(),
            ])->save();

            $this->loyalty->awardSpend(
                $locked->sender,
                (int) $locked->amount,
                LoyaltyTransaction::SOURCE_WALLET_TRANSFER,
                (int) $locked->id,
                'Transfer accepted',
            );

            $message = $this->freshMessage($locked);

            return ['transfer' => $locked, 'error' => null];
        });

        if ($result['error'] === 'expired') {
            throw ValidationException::withMessages([
                'transfer' => ['This transfer has expired and the money was returned to the sender.'],
            ]);
        }

        if ($result['error'] === 'closed') {
            throw ValidationException::withMessages([
                'transfer' => ['This transfer is no longer waiting to be accepted.'],
            ]);
        }

        if ($message !== null) {
            $this->broadcastSafely(new MessageUpdated($message));
        }

        $accepted = $result['transfer'];

        $this->notifications->notify(
            $accepted->sender_id,
            'wallet.transfer_accepted',
            'Transfer accepted',
            $recipient->displayName().' accepted your '.Money::format((int) $accepted->amount, (string) config('atutu.wallet.currency', 'ATT')).' transfer.',
            [
                'transfer_id' => $accepted->id,
                'amount' => (int) $accepted->amount,
                'status' => $accepted->status,
            ],
        );

        return $accepted->load(['sender', 'recipient', 'message.reference']);
    }

    public function returnTransfer(User $actor, WalletTransfer $transfer): WalletTransfer
    {
        if ($actor->id !== $transfer->sender_id && $actor->id !== $transfer->recipient_id) {
            abort(403);
        }

        $message = null;

        $result = DB::transaction(function () use ($actor, $transfer, &$message): array {
            /** @var WalletTransfer $locked */
            $locked = WalletTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();

            if ($locked->isPending() && $locked->isExpired()) {
                $this->expireLocked($locked);

                return ['transfer' => $locked, 'error' => 'expired'];
            }

            if (! $locked->isPending()) {
                return ['transfer' => $locked, 'error' => 'closed'];
            }

            $sender = $locked->sender;
            $this->wallets->credit(
                $sender,
                $locked->amount,
                WalletTransaction::REASON_TRANSFER_REFUND,
                $locked,
                $actor->id === $locked->sender_id ? 'Transfer cancelled' : 'Transfer returned',
            );

            $locked->forceFill([
                'status' => WalletTransfer::STATUS_RETURNED,
                'returned_at' => now(),
            ])->save();

            $message = $this->freshMessage($locked);

            return ['transfer' => $locked, 'error' => null];
        });

        if ($result['error'] !== null) {
            throw ValidationException::withMessages([
                'transfer' => [
                    $result['error'] === 'expired'
                        ? 'This transfer has already expired.'
                        : 'This transfer is no longer waiting for an answer.',
                ],
            ]);
        }

        if ($message !== null) {
            $this->broadcastSafely(new MessageUpdated($message));
        }

        $returned = $result['transfer'];
        $cancelledBySender = $actor->id === $returned->sender_id;

        $this->notifications->notify(
            $cancelledBySender ? $returned->recipient_id : $returned->sender_id,
            $cancelledBySender ? 'wallet.transfer_cancelled' : 'wallet.transfer_returned',
            $cancelledBySender ? 'Transfer cancelled' : 'Transfer returned',
            $cancelledBySender
                ? $actor->displayName().' cancelled the '.Money::format((int) $returned->amount, (string) config('atutu.wallet.currency', 'ATT')).' transfer.'
                : $actor->displayName().' returned your '.Money::format((int) $returned->amount, (string) config('atutu.wallet.currency', 'ATT')).' transfer.',
            [
                'transfer_id' => $returned->id,
                'amount' => (int) $returned->amount,
                'status' => $returned->status,
            ],
        );

        return $returned->load(['sender', 'recipient', 'message.reference']);
    }

    public function payWithCode(
        User $payer,
        User $recipient,
        int $amount,
        ?string $note = null,
    ): WalletTransfer {
        $this->assertAmount($amount);
        $this->assertRecipient($payer, $recipient);

        $fee = $this->wallets->transferFee($amount);

        $transfer = DB::transaction(function () use ($payer, $recipient, $amount, $fee, $note): WalletTransfer {
            $transfer = WalletTransfer::query()->create([
                'number' => $this->number('Q'),
                'kind' => WalletTransfer::KIND_QR,
                'sender_id' => $payer->id,
                'recipient_id' => $recipient->id,
                'amount' => $amount,
                'fee' => $fee,
                'note' => $this->cleanNote($note),
                'status' => WalletTransfer::STATUS_ACCEPTED,
                'accepted_at' => now(),
            ]);

            $this->wallets->transferBetween(
                $payer,
                $recipient,
                $amount,
                WalletTransaction::REASON_QR_PAYMENT,
                WalletTransaction::REASON_QR_RECEIVE,
                $transfer,
                $transfer->note ?? 'QR payment',
                $transfer->note ?? 'QR payment received',
                ['recipient_id' => $recipient->id],
                ['payer_id' => $payer->id],
                $fee,
            );

            $this->loyalty->awardSpend(
                $payer,
                $amount,
                LoyaltyTransaction::SOURCE_WALLET_PAYMENT,
                (int) $transfer->id,
                'QR payment',
            );

            return $transfer->refresh();
        })->load(['sender', 'recipient']);

        $this->notifications->notify(
            $recipient,
            'wallet.payment_received',
            'Payment received',
            $payer->displayName().' paid you '.Money::format($amount, (string) config('atutu.wallet.currency', 'ATT')).'.',
            [
                'transfer_id' => $transfer->id,
                'amount' => $amount,
                'fee' => $fee,
                'status' => $transfer->status,
            ],
        );

        return $transfer;
    }

    /**
     * Send money immediately. Unlike a held transfer the recipient is credited
     * in the same database transaction as the sender's debit.
     */
    public function instant(
        User $payer,
        User $recipient,
        int $amount,
        ?string $note = null,
    ): WalletTransfer {
        $this->assertAmount($amount);
        $this->assertRecipient($payer, $recipient);

        $fee = $this->wallets->transferFee($amount);

        $transfer = DB::transaction(function () use ($payer, $recipient, $amount, $fee, $note): WalletTransfer {
            $transfer = WalletTransfer::query()->create([
                'number' => $this->number('I'),
                'kind' => WalletTransfer::KIND_INSTANT,
                'sender_id' => $payer->id,
                'recipient_id' => $recipient->id,
                'amount' => $amount,
                'fee' => $fee,
                'note' => $this->cleanNote($note),
                'status' => WalletTransfer::STATUS_ACCEPTED,
                'accepted_at' => now(),
            ]);

            $this->wallets->transferBetween(
                $payer,
                $recipient,
                $amount,
                WalletTransaction::REASON_TRANSFER_OUT,
                WalletTransaction::REASON_TRANSFER_IN,
                $transfer,
                $transfer->note ?? 'Transfer',
                $transfer->note ?? 'Transfer received',
                ['recipient_id' => $recipient->id],
                ['sender_id' => $payer->id],
                $fee,
            );

            $this->loyalty->awardSpend(
                $payer,
                $amount,
                LoyaltyTransaction::SOURCE_WALLET_TRANSFER,
                (int) $transfer->id,
                'Transfer',
            );

            return $transfer->refresh();
        })->load(['sender', 'recipient']);

        $this->notifications->notify(
            $recipient,
            'wallet.transfer_received',
            'Money received',
            $payer->displayName().' sent you '.Money::format($amount, (string) config('atutu.wallet.currency', 'ATT')).'.',
            [
                'transfer_id' => $transfer->id,
                'amount' => $amount,
                'fee' => $fee,
                'status' => $transfer->status,
            ],
        );

        return $transfer;
    }

    public function resolveRecipient(User $sender, ?string $identifier = null, ?int $userId = null): User
    {
        $recipient = null;

        if ($userId !== null) {
            $recipient = User::query()->find($userId);
        } else {
            $identifier = trim((string) $identifier);

            if ($identifier === '') {
                throw ValidationException::withMessages([
                    'recipient' => ['Enter a username, phone number or wallet ID.'],
                ]);
            }

            if (Wallet::isAccountNumber($identifier)) {
                $recipient = $this->wallets->userForAccountNumber($identifier);
            } elseif (str_starts_with($identifier, '@')) {
                $recipient = User::query()->byUsername($identifier)->first();
            } elseif (preg_match('/^\+?\d{6,}$/', $identifier)) {
                $recipient = User::query()->byPhone($identifier)->first()
                    ?? User::query()->byUsername($identifier)->first();
            } else {
                $recipient = User::query()->byUsername($identifier)->first()
                    ?? User::query()->byPhone($identifier)->first();
            }
        }

        if ($recipient === null) {
            throw ValidationException::withMessages([
                'recipient' => ['No Atutu account matches this username, phone number or wallet ID.'],
            ]);
        }

        $this->assertRecipient($sender, $recipient);

        return $recipient;
    }

    public function expireIfNeeded(WalletTransfer $transfer): WalletTransfer
    {
        if (! $transfer->isPending() || ! $transfer->isExpired()) {
            return $transfer;
        }

        $message = DB::transaction(function () use ($transfer): ?Message {
            /** @var WalletTransfer|null $locked */
            $locked = WalletTransfer::query()->whereKey($transfer->id)->lockForUpdate()->first();

            if ($locked === null || ! $locked->isPending() || ! $locked->isExpired()) {
                return null;
            }

            $this->expireLocked($locked);

            return $this->freshMessage($locked);
        });

        if ($message !== null) {
            $this->broadcastSafely(new MessageUpdated($message));

            $this->notifications->notify(
                $transfer->sender_id,
                'wallet.transfer_expired',
                'Transfer expired',
                Money::format((int) $transfer->amount, (string) config('atutu.wallet.currency', 'ATT')).' was returned to your wallet.',
                [
                    'transfer_id' => $transfer->id,
                    'amount' => (int) $transfer->amount,
                    'status' => WalletTransfer::STATUS_RETURNED,
                ],
            );
        }

        return $transfer->refresh();
    }

    public function expireDue(): int
    {
        $expired = 0;

        WalletTransfer::query()
            ->where('status', WalletTransfer::STATUS_PENDING)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->orderBy('id')
            ->chunkById(100, function ($transfers) use (&$expired): void {
                foreach ($transfers as $transfer) {
                    $expiredNow = false;

                    $message = DB::transaction(function () use ($transfer, &$expiredNow): ?Message {
                        /** @var WalletTransfer $locked */
                        $locked = WalletTransfer::query()->whereKey($transfer->id)->lockForUpdate()->first();

                        if ($locked === null || ! $locked->isPending() || ! $locked->isExpired()) {
                            return null;
                        }

                        $this->expireLocked($locked);
                        $expiredNow = true;

                        return $this->freshMessage($locked);
                    });

                    if ($message !== null) {
                        $this->broadcastSafely(new MessageUpdated($message));
                    }

                    if ($expiredNow) {
                        $expired++;

                        $this->notifications->notify(
                            $transfer->sender_id,
                            'wallet.transfer_expired',
                            'Transfer expired',
                            Money::format((int) $transfer->amount, (string) config('atutu.wallet.currency', 'ATT')).' was returned to your wallet.',
                            [
                                'transfer_id' => $transfer->id,
                                'amount' => (int) $transfer->amount,
                                'status' => WalletTransfer::STATUS_RETURNED,
                            ],
                        );
                    }
                }
            });

        return $expired;
    }

    private function expireLocked(WalletTransfer $transfer): void
    {
        $this->wallets->credit(
            $transfer->sender,
            $transfer->amount,
            WalletTransaction::REASON_TRANSFER_REFUND,
            $transfer,
            'Expired transfer returned',
        );

        $transfer->forceFill([
            'status' => WalletTransfer::STATUS_EXPIRED,
            'returned_at' => now(),
        ])->save();
    }

    private function freshMessage(WalletTransfer $transfer): ?Message
    {
        if ($transfer->message_id === null) {
            return null;
        }

        return Message::query()
            ->with(['sender', 'reactions', 'replyTo.sender', 'reference'])
            ->find($transfer->message_id);
    }

    private function assertRecipient(User $sender, User $recipient): void
    {
        if ($sender->id === $recipient->id) {
            throw ValidationException::withMessages([
                'recipient_id' => ['You cannot send money to yourself.'],
            ]);
        }

        if ($recipient->isBanned() || $recipient->isDeactivated()) {
            throw ValidationException::withMessages([
                'recipient_id' => ['This account cannot receive money right now.'],
            ]);
        }

        if ($this->privacy->blockedBetween($sender, $recipient)) {
            abort(403, 'You cannot send money to this person.');
        }
    }

    private function assertAmount(int $amount): void
    {
        $minimum = max(1, (int) config('atutu.wallet.transfer_min', 100));
        $maximum = max($minimum, (int) config('atutu.wallet.transfer_max', 5000000));

        if ($amount < $minimum || $amount > $maximum) {
            throw ValidationException::withMessages([
                'amount' => ["Transfer amount must be between {$minimum} and {$maximum}."],
            ]);
        }
    }

    private function cleanNote(?string $note): ?string
    {
        $note = trim((string) $note);

        return $note === '' ? null : Str::limit($note, 100, '');
    }

    private function expiryHours(): int
    {
        return max(1, (int) config('atutu.wallet.transfer_expiry_hours', 24));
    }

    private function number(string $prefix): string
    {
        return $prefix.now()->format('ymd').strtoupper(Str::random(10));
    }
}
