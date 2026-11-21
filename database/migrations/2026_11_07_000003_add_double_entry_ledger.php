<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Contra accounts that receive the other leg of every wallet movement.
     *
     * @var array<string, string>
     */
    private array $systemAccounts = [
        'gateway' => 'Payment gateway clearing',
        'escrow' => 'Wallet escrow',
        'platform_revenue' => 'Platform revenue',
        'shop_clearing' => 'Shop clearing',
        'adjustments' => 'Manual adjustments',
    ];

    /**
     * @var array<string, string>
     */
    private array $reasonAccounts = [
        'topup' => 'gateway',
        'payout' => 'gateway',
        'purchase' => 'shop_clearing',
        'refund' => 'shop_clearing',
        'vendor_sale' => 'shop_clearing',
        'vendor_reversal' => 'shop_clearing',
        'membership' => 'platform_revenue',
        'business_account' => 'platform_revenue',
        'business_addon' => 'platform_revenue',
        'adjustment' => 'adjustments',
        'transfer_out' => 'escrow',
        'transfer_in' => 'escrow',
        'transfer_refund' => 'escrow',
        'qr_payment' => 'escrow',
        'qr_receive' => 'escrow',
        'red_packet_out' => 'escrow',
        'red_packet_in' => 'escrow',
        'red_packet_refund' => 'escrow',
    ];

    public function up(): void
    {
        Schema::table('wallets', function (Blueprint $table) {
            $table->string('type', 20)->default('user')->after('id');
            $table->string('code', 40)->nullable()->unique()->after('type');
            $table->string('name', 80)->nullable()->after('code');
            $table->foreignId('user_id')->nullable()->change();
        });

        Schema::table('wallet_transactions', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->change();
            $table->string('entry_group', 26)->nullable()->after('id');
            $table->foreignId('counterparty_wallet_id')->nullable()->after('user_id')
                ->constrained('wallets')
                ->nullOnDelete();
            $table->index('entry_group');
        });

        $this->seedSystemAccounts();
        $this->backfillCounterpartyLegs();
    }

    public function down(): void
    {
        $systemIds = DB::table('wallets')->where('type', 'system')->pluck('id');

        DB::table('wallet_transactions')->whereIn('wallet_id', $systemIds)->delete();
        DB::table('wallet_transactions')->update([
            'entry_group' => null,
            'counterparty_wallet_id' => null,
        ]);
        DB::table('wallets')->whereIn('id', $systemIds)->delete();

        Schema::table('wallet_transactions', function (Blueprint $table) {
            $table->dropForeign(['counterparty_wallet_id']);
            $table->dropIndex(['entry_group']);
            $table->dropColumn(['entry_group', 'counterparty_wallet_id']);
        });

        Schema::table('wallet_transactions', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable(false)->change();
        });

        Schema::table('wallets', function (Blueprint $table) {
            $table->dropUnique(['code']);
            $table->dropColumn(['type', 'code', 'name']);
        });

        Schema::table('wallets', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable(false)->change();
        });
    }

    private function seedSystemAccounts(): void
    {
        $now = now();
        $currency = (string) config('atutu.wallet.currency', 'ATT');

        foreach ($this->systemAccounts as $code => $name) {
            DB::table('wallets')->updateOrInsert(
                ['code' => $code],
                [
                    'user_id' => null,
                    'type' => 'system',
                    'name' => $name,
                    'balance' => 0,
                    'currency' => $currency,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            );
        }
    }

    private function backfillCounterpartyLegs(): void
    {
        $accounts = DB::table('wallets')
            ->where('type', 'system')
            ->pluck('id', 'code')
            ->all();

        $balances = DB::table('wallets')
            ->whereIn('id', array_values($accounts))
            ->pluck('balance', 'code')
            ->all();

        $rows = DB::table('wallet_transactions')
            ->whereNull('entry_group')
            ->orderBy('id')
            ->get();

        $paired = [];

        foreach ($rows as $row) {
            if (isset($paired[$row->id])) {
                continue;
            }

            // QR payments already have both user legs; pair them instead of
            // inventing a second system leg.
            if ($row->reason === 'qr_payment' && $row->reference_type !== null) {
                $match = DB::table('wallet_transactions')
                    ->where('reference_type', $row->reference_type)
                    ->where('reference_id', $row->reference_id)
                    ->where('reason', 'qr_receive')
                    ->where('amount', $row->amount)
                    ->where('wallet_id', '!=', $row->wallet_id)
                    ->whereNull('entry_group')
                    ->orderBy('id')
                    ->first();

                if ($match !== null) {
                    $entryGroup = (string) Str::ulid();

                    DB::table('wallet_transactions')->where('id', $row->id)->update([
                        'entry_group' => $entryGroup,
                        'counterparty_wallet_id' => $match->wallet_id,
                    ]);

                    DB::table('wallet_transactions')->where('id', $match->id)->update([
                        'entry_group' => $entryGroup,
                        'counterparty_wallet_id' => $row->wallet_id,
                    ]);

                    $paired[$match->id] = true;

                    continue;
                }
            }

            $accountCode = $this->reasonAccounts[$row->reason] ?? 'adjustments';
            $accountId = $accounts[$accountCode] ?? null;

            if ($accountId === null) {
                Log::warning('Unable to backfill wallet ledger counterparty.', [
                    'wallet_transaction_id' => $row->id,
                    'reason' => $row->reason,
                    'account' => $accountCode,
                ]);

                continue;
            }

            $counterpartyType = $row->type === 'credit' ? 'debit' : 'credit';
            $delta = $counterpartyType === 'credit' ? $row->amount : -$row->amount;
            $balances[$accountCode] = (int) ($balances[$accountCode] ?? 0) + $delta;

            $entryGroup = (string) Str::ulid();

            DB::table('wallet_transactions')->insert([
                'wallet_id' => $accountId,
                'user_id' => null,
                'type' => $counterpartyType,
                'reason' => $row->reason,
                'amount' => $row->amount,
                'balance_after' => $balances[$accountCode],
                'reference_type' => $row->reference_type,
                'reference_id' => $row->reference_id,
                'description' => $row->description,
                'metadata' => $row->metadata,
                'entry_group' => $entryGroup,
                'counterparty_wallet_id' => $row->wallet_id,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ]);

            DB::table('wallet_transactions')->where('id', $row->id)->update([
                'entry_group' => $entryGroup,
                'counterparty_wallet_id' => $accountId,
            ]);
        }

        foreach ($balances as $code => $balance) {
            if (isset($accounts[$code])) {
                DB::table('wallets')->where('id', $accounts[$code])->update([
                    'balance' => $balance,
                    'updated_at' => now(),
                ]);
            }
        }
    }
};
