<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wallets', function (Blueprint $table) {
            $table->string('status', 16)->default('active')->after('currency');
            $table->timestamp('restricted_at')->nullable()->after('status');
            $table->string('restriction_reason', 255)->nullable()->after('restricted_at');
            $table->index('status');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('wallet_pin_hash')->nullable()->after('password');
            $table->timestamp('wallet_pin_set_at')->nullable()->after('wallet_pin_hash');
        });

        Schema::table('wallet_withdrawals', function (Blueprint $table) {
            $table->bigInteger('fee')->default(0)->after('amount');
            $table->bigInteger('net_amount')->nullable()->after('fee');
            $table->timestamp('cancelled_at')->nullable()->after('processed_at');
            $table->index(['status', 'created_at']);
        });

        Schema::table('wallet_transfers', function (Blueprint $table) {
            $table->bigInteger('fee')->default(0)->after('amount');
            $table->index(['status', 'created_at']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->string('reference', 40)->nullable()->unique()->after('gateway_reference');
            $table->timestamp('cancelled_at')->nullable()->after('refunded_at');
            $table->index(['gateway', 'status', 'created_at']);
        });

        // Existing withdrawals keep their full amount as the receiving amount.
        DB::table('wallet_withdrawals')
            ->whereNull('net_amount')
            ->update(['net_amount' => DB::raw('amount')]);

        $this->backfillPaymentReferences();
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique(['reference']);
            $table->dropIndex(['gateway', 'status', 'created_at']);
            $table->dropColumn(['reference', 'cancelled_at']);
        });

        Schema::table('wallet_transfers', function (Blueprint $table) {
            $table->dropIndex(['status', 'created_at']);
            $table->dropColumn('fee');
        });

        Schema::table('wallet_withdrawals', function (Blueprint $table) {
            $table->dropIndex(['status', 'created_at']);
            $table->dropColumn(['fee', 'net_amount', 'cancelled_at']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['wallet_pin_hash', 'wallet_pin_set_at']);
        });

        Schema::table('wallets', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->dropColumn(['status', 'restricted_at', 'restriction_reason']);
        });
    }

    private function backfillPaymentReferences(): void
    {
        DB::table('payments')
            ->whereNull('reference')
            ->orderBy('id')
            ->chunkById(200, function ($payments): void {
                foreach ($payments as $payment) {
                    $created = $payment->created_at ?? now();
                    $date = is_string($created)
                        ? date('ymd', strtotime($created))
                        : now()->format('ymd');

                    DB::table('payments')->where('id', $payment->id)->update([
                        'reference' => 'DEP-'.$date.'-'.str_pad((string) $payment->id, 6, '0', STR_PAD_LEFT),
                    ]);
                }
            });
    }
};
