<?php

namespace App\Modules\PointBid\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\PointBid\Models\PointBidDispute;
use App\Modules\PointBid\Models\PointBidDisputeMessage;
use App\Modules\PointBid\Models\PointBidPrivateTransaction;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Post-settlement disputes. PointBid pays sellers as soon as a deal confirms,
 * so a refund is clawed back: the seller returns what they were paid and the
 * platform gives its commission back until the buyer is made whole.
 */
class DisputeService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly NotificationService $notifications,
        private readonly PointBidAuditService $audit,
        private readonly TrustScoreService $trust,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function open(User $opener, PointBidPrivateTransaction $transaction, array $attributes): PointBidDispute
    {
        if (! $transaction->isConfirmed()) {
            throw ValidationException::withMessages([
                'transaction' => ['Only settled deals can be disputed.'],
            ]);
        }

        if (! $transaction->isParticipant($opener)) {
            abort(403);
        }

        if ($this->windowClosed($transaction)) {
            throw ValidationException::withMessages([
                'transaction' => ['The dispute window for this deal closed '.(int) config('atutu.pointbid.dispute_window_days', 30).' days after it settled.'],
            ]);
        }

        if (PointBidDispute::query()->where('pointbid_private_transaction_id', $transaction->id)->exists()) {
            throw ValidationException::withMessages([
                'transaction' => ['This deal already has a dispute on record.'],
            ]);
        }

        $isSeller = (int) $opener->id === (int) $transaction->seller_id;

        $dispute = DB::transaction(function () use ($opener, $transaction, $attributes, $isSeller): PointBidDispute {
            $dispute = PointBidDispute::query()->create([
                'pointbid_private_transaction_id' => $transaction->id,
                'marketplace_listing_id' => $transaction->marketplace_listing_id,
                'opener_id' => $opener->id,
                'respondent_id' => $isSeller ? $transaction->buyer_id : $transaction->seller_id,
                'opener_role' => $isSeller ? PointBidDispute::ROLE_SELLER : PointBidDispute::ROLE_BUYER,
                'reason' => (string) $attributes['reason'],
                'description' => trim((string) $attributes['description']),
                'amount_claimed' => isset($attributes['amount_claimed']) && $attributes['amount_claimed'] !== ''
                    ? (int) $attributes['amount_claimed']
                    : null,
                'status' => PointBidDispute::STATUS_OPEN,
            ]);

            PointBidDisputeMessage::query()->create([
                'pointbid_dispute_id' => $dispute->id,
                'user_id' => $opener->id,
                'body' => trim((string) $attributes['description']),
                'internal' => false,
            ]);

            $this->audit->log($opener, 'pointbid.dispute_opened', $dispute, [
                'pointbid_private_transaction_id' => (int) $transaction->id,
                'reason' => $dispute->reason,
            ]);

            return $dispute;
        });

        $this->refreshParties($dispute);
        $this->notifyParty($dispute, $dispute->respondent_id, 'pointbid.dispute_opened', 'A PointBid deal is in dispute', (string) $dispute->reason);

        return $dispute->load(['messages.author', 'opener', 'respondent']);
    }

    public function message(User $author, PointBidDispute $dispute, string $body, bool $internal = false): PointBidDisputeMessage
    {
        if (! $dispute->isParty($author) && ! $author->isAdmin()) {
            abort(403);
        }

        if (! $dispute->isOpen()) {
            throw ValidationException::withMessages([
                'body' => ['This dispute is closed.'],
            ]);
        }

        $internal = $internal && $author->isAdmin();
        $limit = max(1, (int) config('atutu.pointbid.dispute_message_limit', 5000));

        if (mb_strlen($body) > $limit) {
            throw ValidationException::withMessages([
                'body' => ['Keep dispute notes to '.$limit.' characters or fewer.'],
            ]);
        }

        $message = PointBidDisputeMessage::query()->create([
            'pointbid_dispute_id' => $dispute->id,
            'user_id' => $author->id,
            'body' => trim($body),
            'internal' => $internal,
        ]);

        $this->audit->log($author, 'pointbid.dispute_message', $dispute, [
            'internal' => $internal,
        ]);

        if (! $internal) {
            foreach ([(int) $dispute->opener_id, (int) $dispute->respondent_id] as $userId) {
                if ($userId !== (int) $author->id) {
                    $this->notifyParty($dispute, $userId, 'pointbid.dispute_message', 'New message on a PointBid dispute', null);
                }
            }
        }

        return $message;
    }

    public function claim(User $moderator, PointBidDispute $dispute): PointBidDispute
    {
        if (! $dispute->isOpen()) {
            throw ValidationException::withMessages([
                'dispute' => ['Only open disputes can be taken for review.'],
            ]);
        }

        $dispute->forceFill(['status' => PointBidDispute::STATUS_UNDER_REVIEW])->save();

        $this->audit->log($moderator, 'pointbid.dispute_claimed', $dispute);

        foreach ([(int) $dispute->opener_id, (int) $dispute->respondent_id] as $userId) {
            $this->notifyParty($dispute, $userId, 'pointbid.dispute_claimed', 'A moderator is reviewing your dispute', null);
        }

        return $dispute;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function resolve(User $moderator, PointBidDispute $dispute, array $attributes): PointBidDispute
    {
        if (! $dispute->isOpen()) {
            throw ValidationException::withMessages([
                'dispute' => ['This dispute is already closed.'],
            ]);
        }

        $resolution = (string) $attributes['resolution'];
        $transaction = PointBidPrivateTransaction::query()->findOrFail((int) $dispute->pointbid_private_transaction_id);
        $price = (int) $transaction->final_price;
        $commission = (int) $transaction->commission_amount;

        $refund = match ($resolution) {
            PointBidDispute::RESOLUTION_REFUND_BUYER => $price,
            PointBidDispute::RESOLUTION_SPLIT => (int) ($attributes['refund_amount'] ?? 0),
            default => 0,
        };

        if ($resolution === PointBidDispute::RESOLUTION_SPLIT && ($refund < 1 || $refund >= $price)) {
            throw ValidationException::withMessages([
                'refund_amount' => ['A split must refund between 1 and '.max(1, $price - 1).' '.$transaction->currency.'.'],
            ]);
        }

        $seller = User::query()->findOrFail((int) $transaction->seller_id);
        $buyer = User::query()->findOrFail((int) $transaction->buyer_id);
        $payout = max(0, $price - $commission);

        $dispute = DB::transaction(function () use ($dispute, $moderator, $resolution, $attributes, $refund, $seller, $buyer, $payout, $transaction): PointBidDispute {
            $fromSeller = min($refund, $payout);
            $fromPlatform = $refund - $fromSeller;
            $label = 'PointBid dispute #'.$dispute->id;

            if ($fromSeller > 0) {
                $this->wallets->debit(
                    $seller,
                    $fromSeller,
                    WalletTransaction::REASON_POINTBID_SALE_REVERSAL,
                    $dispute,
                    'Dispute clawback: '.$label,
                    [
                        'purpose' => 'pointbid_dispute',
                        'dispute_id' => (int) $dispute->id,
                        'transaction_id' => (int) $transaction->id,
                        'buyer_id' => (int) $buyer->id,
                    ],
                    true,
                );
            }

            if ($fromPlatform > 0) {
                $this->wallets->reversePointBidCommission(
                    $fromPlatform,
                    $dispute,
                    'Dispute commission refund: '.$label,
                    [
                        'purpose' => 'pointbid_dispute',
                        'dispute_id' => (int) $dispute->id,
                        'transaction_id' => (int) $transaction->id,
                    ],
                );
            }

            if ($refund > 0) {
                $this->wallets->credit(
                    $buyer,
                    $refund,
                    WalletTransaction::REASON_POINTBID_REFUND,
                    $dispute,
                    'Dispute refund: '.$label,
                    [
                        'purpose' => 'pointbid_dispute',
                        'dispute_id' => (int) $dispute->id,
                        'transaction_id' => (int) $transaction->id,
                        'seller_id' => (int) $seller->id,
                    ],
                );
            }

            $dispute->forceFill([
                'status' => PointBidDispute::STATUS_RESOLVED,
                'resolution' => $resolution,
                'resolution_note' => isset($attributes['note']) && trim((string) $attributes['note']) !== ''
                    ? trim((string) $attributes['note'])
                    : null,
                'refund_amount' => $refund > 0 ? $refund : null,
                'seller_amount' => $fromSeller > 0 ? $fromSeller : null,
                'resolved_by' => $moderator->id,
                'resolved_at' => now(),
            ])->save();

            $this->audit->log($moderator, 'pointbid.dispute_resolved', $dispute, [
                'resolution' => $resolution,
                'refund_amount' => $refund,
                'seller_clawback' => $fromSeller,
                'commission_refunded' => $fromPlatform,
            ]);

            return $dispute;
        });

        $this->refreshParties($dispute);

        foreach ([(int) $dispute->opener_id, (int) $dispute->respondent_id] as $userId) {
            $this->notifyParty(
                $dispute,
                $userId,
                'pointbid.dispute_resolved',
                'Your PointBid dispute was resolved',
                $refund > 0
                    ? Money::format($refund, config('atutu.pointbid.currency', 'MMK')).' was refunded to the buyer.'
                    : 'The deal stands as settled; no money moved.',
            );
        }

        return $dispute->load(['messages.author', 'opener', 'respondent', 'resolver']);
    }

    public function dismiss(User $moderator, PointBidDispute $dispute, ?string $note): PointBidDispute
    {
        if (! $dispute->isOpen()) {
            throw ValidationException::withMessages([
                'dispute' => ['This dispute is already closed.'],
            ]);
        }

        $dispute->forceFill([
            'status' => PointBidDispute::STATUS_DISMISSED,
            'resolution' => PointBidDispute::RESOLUTION_NO_FAULT,
            'resolution_note' => $note === null || trim($note) === '' ? null : trim($note),
            'resolved_by' => $moderator->id,
            'resolved_at' => now(),
        ])->save();

        $this->audit->log($moderator, 'pointbid.dispute_dismissed', $dispute);
        $this->refreshParties($dispute);

        foreach ([(int) $dispute->opener_id, (int) $dispute->respondent_id] as $userId) {
            $this->notifyParty($dispute, $userId, 'pointbid.dispute_resolved', 'Your PointBid dispute was dismissed', null);
        }

        return $dispute;
    }

    public function deadlineFor(PointBidPrivateTransaction $transaction): ?Carbon
    {
        $settledAt = $transaction->confirmed_at;

        return $settledAt === null
            ? null
            : $settledAt->copy()->addDays(max(1, (int) config('atutu.pointbid.dispute_window_days', 30)));
    }

    public function windowOpens(PointBidPrivateTransaction $transaction): bool
    {
        return ! $this->windowClosed($transaction);
    }

    private function windowClosed(PointBidPrivateTransaction $transaction): bool
    {
        $deadline = $this->deadlineFor($transaction);

        return $deadline !== null && $deadline->isPast();
    }

    private function refreshParties(PointBidDispute $dispute): void
    {
        foreach ([(int) $dispute->opener_id, (int) $dispute->respondent_id] as $userId) {
            $user = User::query()->find($userId);

            if ($user !== null) {
                $this->trust->recalculate($user);
            }
        }
    }

    private function notifyParty(PointBidDispute $dispute, int $userId, string $type, string $title, ?string $body): void
    {
        $this->notifications->notify($userId, $type, $title, $body, [
            'marketplace_listing_id' => (int) $dispute->marketplace_listing_id,
            'pointbid_private_transaction_id' => (int) $dispute->pointbid_private_transaction_id,
            'pointbid_dispute_id' => (int) $dispute->id,
        ]);
    }
}
