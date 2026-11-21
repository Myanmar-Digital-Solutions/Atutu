<?php

namespace App\Modules\Wallet\Support;

use App\Modules\Bills\Models\BillPayment;
use App\Modules\LostFound\Models\LostFoundClaim;
use App\Modules\LostFound\Models\LostFoundPost;
use App\Modules\Payments\Models\Payment;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\RedPacket;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Models\WalletTransfer;
use App\Modules\Wallet\Models\WalletWithdrawal;

class WalletTransactionPresenter
{
    /**
     * @return array<string, mixed>
     */
    public function present(WalletTransaction $transaction): array
    {
        $reference = $transaction->reference;
        $referenceNumber = null;
        $referenceStatus = null;
        $counterparty = null;
        $counterpartyUser = null;
        $fee = 0;
        $method = null;

        if ($reference instanceof WalletTransfer) {
            $reference->loadMissing(['sender', 'recipient']);
            $referenceNumber = $reference->number;
            $referenceStatus = $reference->status;
            $fee = (int) $reference->fee;

            $other = $transaction->user_id === $reference->sender_id
                ? $reference->recipient
                : $reference->sender;

            $counterparty = $other?->displayName();
            $counterpartyUser = $this->userPayload($other);
        } elseif ($reference instanceof WalletWithdrawal) {
            $reference->loadMissing('paymentMethod');
            $referenceNumber = $reference->number;
            $referenceStatus = $reference->status;
            $fee = (int) $reference->fee;
            $method = $reference->paymentMethod?->label();
        } elseif ($reference instanceof Payment) {
            $reference->loadMissing('paymentMethod');
            $referenceNumber = $reference->reference;
            $referenceStatus = $reference->status;
            $method = $reference->paymentMethod?->label();
        } elseif ($reference instanceof RedPacket) {
            $reference->loadMissing('sender');
            $referenceNumber = $reference->number;
            $referenceStatus = $reference->status;

            if ($transaction->user_id !== $reference->sender_id) {
                $counterparty = $reference->sender?->displayName();
                $counterpartyUser = $this->userPayload($reference->sender);
            }
        } elseif ($reference instanceof BillPayment) {
            $referenceNumber = $reference->reference;
            $referenceStatus = $reference->status;
            $counterparty = $reference->provider?->name;
        } elseif ($reference instanceof LostFoundPost) {
            $referenceNumber = $reference->number;
            $referenceStatus = $reference->status;
        } elseif ($reference instanceof LostFoundClaim) {
            $reference->loadMissing(['post.user', 'claimant']);
            $post = $reference->post;

            if ($post !== null) {
                $referenceNumber = $post->number;
                $counterpartyPoster = $post->isLost() ? $post->user : $reference->claimant;
                $counterpartyReceiver = $post->isLost() ? $reference->claimant : $post->user;
                $other = (int) $transaction->user_id === (int) $counterpartyPoster?->id
                    ? $counterpartyReceiver
                    : $counterpartyPoster;

                $counterparty = $other?->displayName();
                $counterpartyUser = $this->userPayload($other);
            }

            $referenceStatus = $reference->status;
        }

        $amount = (int) $transaction->amount;
        $signed = $transaction->type === WalletTransaction::TYPE_CREDIT ? $amount : -$amount;

        return [
            'id' => $transaction->id,
            'type' => $transaction->type,
            'direction' => $signed >= 0 ? 'in' : 'out',
            'reason' => $transaction->reason,
            'amount' => $amount,
            'currency' => $transaction->currency,
            'signed_amount' => $signed,
            'fee' => $fee,
            'balance_before' => (int) $transaction->balance_after - $signed,
            'balance_after' => (int) $transaction->balance_after,
            'description' => $transaction->description,
            'counterparty' => $counterparty,
            'counterparty_user' => $counterpartyUser,
            'payment_method' => $method,
            'reference_number' => $referenceNumber,
            'reference_status' => $referenceStatus,
            'reference_type' => $transaction->reference_type === null
                ? null
                : class_basename($transaction->reference_type),
            'reference_id' => $transaction->reference_id,
            'has_receipt' => $reference instanceof Payment
                ? $reference->receipt_path !== null
                : ($reference instanceof WalletTransfer || $reference instanceof WalletWithdrawal),
            'created_at' => optional($transaction->created_at)->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function userPayload(?User $user): ?array
    {
        if ($user === null) {
            return null;
        }

        return [
            'id' => $user->id,
            'name' => $user->displayName(),
            'username' => $user->username,
            'avatar_url' => $user->avatar_url,
        ];
    }
}
