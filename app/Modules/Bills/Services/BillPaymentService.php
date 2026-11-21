<?php

namespace App\Modules\Bills\Services;

use App\Modules\Bills\Models\BillAccount;
use App\Modules\Bills\Models\BillPayment;
use App\Modules\Bills\Models\BillProduct;
use App\Modules\Bills\Models\BillProvider;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Memberships\Services\LoyaltyService;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BillPaymentService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly MockBillerGateway $gateway,
        private readonly NotificationService $notifications,
        private readonly LoyaltyService $loyalty,
    ) {}

    /**
     * @return array{
     *     kind: string,
     *     account_number: string,
     *     product: BillProduct|null,
     *     amount: int,
     *     fee: int,
     *     total: int,
     *     currency: string,
     *     bill: array<string, mixed>|null
     * }
     */
    public function quote(
        BillProvider $provider,
        string $accountNumber,
        ?int $productId = null,
        ?int $amount = null,
    ): array {
        $account = $this->normalizeAccount($provider, $accountNumber);
        $currency = (string) config('atutu.bills.currency', config('atutu.wallet.currency', 'ATT'));

        if ($provider->isUtility()) {
            if ($productId !== null) {
                throw ValidationException::withMessages([
                    'product_id' => ['This provider is paid by account, not by package.'],
                ]);
            }

            $bill = $this->gateway->lookup($provider, $account);

            return [
                'kind' => BillPayment::KIND_BILL,
                'account_number' => $account,
                'product' => null,
                'amount' => (int) $bill['amount'],
                'fee' => 0,
                'total' => (int) $bill['amount'],
                'currency' => $currency,
                'bill' => $bill,
            ];
        }

        $product = null;
        $kind = BillPayment::KIND_TOPUP;

        if ($productId !== null) {
            $product = BillProduct::query()
                ->active()
                ->where('bill_provider_id', $provider->id)
                ->find($productId);

            if ($product === null) {
                throw ValidationException::withMessages([
                    'product_id' => ['Choose an active package from this provider.'],
                ]);
            }

            $kind = $product->isData() ? BillPayment::KIND_DATA : BillPayment::KIND_TOPUP;
            $amount = (int) $product->amount;
        } elseif ($amount === null) {
            throw ValidationException::withMessages([
                'amount' => ['Choose a data package or enter a top-up amount.'],
            ]);
        }

        $minimum = max(1, (int) config('atutu.bills.min_amount', 500));
        $maximum = max($minimum, (int) config('atutu.bills.max_amount', 500000));

        if ($amount < $minimum || $amount > $maximum) {
            throw ValidationException::withMessages([
                'amount' => ["Top-up amount must be between {$minimum} and {$maximum} {$currency}."],
            ]);
        }

        return [
            'kind' => $kind,
            'account_number' => $account,
            'product' => $product,
            'amount' => (int) $amount,
            'fee' => 0,
            'total' => (int) $amount,
            'currency' => $currency,
            'bill' => null,
        ];
    }

    public function pay(
        User $user,
        BillProvider $provider,
        string $accountNumber,
        ?int $productId = null,
        ?int $amount = null,
        ?string $nickname = null,
    ): BillPayment {
        if (app()->isProduction()
            && config('atutu.bills.driver', 'mock') === 'mock'
            && ! (bool) config('atutu.bills.allow_mock', false)) {
            throw new \RuntimeException(
                'The mock biller cannot settle payments in production. Configure a real biller or set ATUTU_BILLS_ALLOW_MOCK=true for a controlled demo.'
            );
        }

        $quote = $this->quote($provider, $accountNumber, $productId, $amount);
        $nickname = $nickname !== null && trim($nickname) !== '' ? trim($nickname) : null;

        $payment = DB::transaction(function () use ($user, $provider, $quote, $nickname): BillPayment {
            $account = BillAccount::query()->firstOrNew([
                'user_id' => $user->id,
                'bill_provider_id' => $provider->id,
                'account_number' => $quote['account_number'],
            ]);
            $account->last_used_at = now();

            if ($nickname !== null) {
                $account->nickname = $nickname;
            }

            $account->save();

            // Serialize per saved account so the duplicate-bill check below
            // cannot be raced by two concurrent payments.
            BillAccount::query()->whereKey($account->id)->lockForUpdate()->first();

            if ($quote['kind'] === BillPayment::KIND_BILL && isset($quote['bill']['bill_number'])) {
                $alreadyPaid = BillPayment::query()
                    ->where('bill_provider_id', $provider->id)
                    ->where('account_number', $quote['account_number'])
                    ->where('kind', BillPayment::KIND_BILL)
                    ->where('status', BillPayment::STATUS_PAID)
                    ->where('metadata->bill->bill_number', $quote['bill']['bill_number'])
                    ->exists();

                if ($alreadyPaid) {
                    throw ValidationException::withMessages([
                        'account_number' => ['Bill '.$quote['bill']['bill_number'].' has already been paid.'],
                    ]);
                }
            }

            /** @var BillProduct|null $product */
            $product = $quote['product'];

            $payment = BillPayment::query()->create([
                'reference' => $this->reference(),
                'user_id' => $user->id,
                'bill_provider_id' => $provider->id,
                'bill_product_id' => $product?->id,
                'bill_account_id' => $account->id,
                'kind' => $quote['kind'],
                'account_number' => $quote['account_number'],
                'customer_name' => $quote['bill']['customer_name'] ?? null,
                'amount' => $quote['amount'],
                'fee' => $quote['fee'],
                'total' => $quote['total'],
                'currency' => $quote['currency'],
                'status' => BillPayment::STATUS_PAID,
                'paid_at' => now(),
                'metadata' => array_filter([
                    'bill' => $quote['bill'],
                    'validity_days' => $product?->validity_days,
                    'account_label' => $provider->account_label,
                ], fn ($value) => $value !== null),
            ]);

            $transaction = $this->wallets->debit(
                $user,
                $quote['total'],
                WalletTransaction::REASON_BILL_PAYMENT,
                $payment,
                $this->description($provider, $quote['kind'], $quote['account_number'], $product),
                [
                    'payment_id' => $payment->id,
                    'reference' => $payment->reference,
                    'provider_slug' => $provider->slug,
                    'category' => $provider->category,
                    'kind' => $quote['kind'],
                ],
            );

            $payment->forceFill(['wallet_transaction_id' => $transaction->id])->save();

            $this->loyalty->awardSpend(
                $user,
                (int) $payment->total,
                LoyaltyTransaction::SOURCE_BILL_PAYMENT,
                (int) $payment->id,
                $this->description($provider, $quote['kind'], $quote['account_number'], $product),
            );

            return $payment->fresh(['provider', 'product']);
        });

        $this->notifications->notify(
            $user,
            'bill.paid',
            'Bill paid',
            Money::format((int) $payment->total, $payment->currency).' paid to '.$provider->name.'.',
            [
                'payment_id' => $payment->id,
                'reference' => $payment->reference,
                'provider_slug' => $provider->slug,
                'category' => $provider->category,
                'kind' => $payment->kind,
                'status' => $payment->status,
                'amount' => $payment->total,
                'currency' => $payment->currency,
            ],
        );

        return $payment;
    }

    public function normalizeAccount(BillProvider $provider, string $account): string
    {
        if ($provider->isMobile()) {
            $compact = preg_replace('/[^0-9+]/', '', trim($account)) ?? '';

            if (str_starts_with($compact, '+959')) {
                $digits = substr($compact, 1);
            } elseif (str_starts_with($compact, '959')) {
                $digits = $compact;
            } elseif (str_starts_with($compact, '09')) {
                $digits = '959'.substr($compact, 2);
            } elseif (str_starts_with($compact, '9')) {
                $digits = '959'.$compact;
            } else {
                $digits = '';
            }

            if (! preg_match('/^959\d{7,9}$/', $digits)) {
                throw ValidationException::withMessages([
                    'account_number' => ['Enter a valid Myanmar phone number (09… or +959…).'],
                ]);
            }

            return '+'.$digits;
        }

        $compact = strtoupper((string) preg_replace('/[\s-]+/', '', trim($account)));

        if (! preg_match('/^[A-Z0-9\/]{3,32}$/', $compact)) {
            throw ValidationException::withMessages([
                'account_number' => ['Enter a valid '.strtolower($provider->account_label).'.'],
            ]);
        }

        return $compact;
    }

    private function reference(): string
    {
        return 'BIL-'.now()->format('ymd').'-'.strtoupper(Str::random(8));
    }

    private function description(
        BillProvider $provider,
        string $kind,
        string $account,
        ?BillProduct $product,
    ): string {
        return match ($kind) {
            BillPayment::KIND_DATA => $provider->name.' '.$product?->name,
            BillPayment::KIND_BILL => $provider->name.' bill '.$account,
            default => $provider->name.' top-up '.$account,
        };
    }
}
