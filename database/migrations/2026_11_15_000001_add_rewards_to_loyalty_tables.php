<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loyalty_accounts', function (Blueprint $table) {
            $table->unsignedBigInteger('lifetime_spend')->default(0)->after('lifetime_points');
        });

        Schema::table('loyalty_transactions', function (Blueprint $table) {
            $table->unsignedBigInteger('spend_amount')->default(0)->after('points');
            $table->string('source', 30)->nullable()->after('reason');
            $table->unsignedBigInteger('source_id')->nullable()->after('source');

            $table->unique(['user_id', 'source', 'source_id'], 'loyalty_source_unique');
        });

        $spendByUser = DB::table('orders')
            ->where('payment_status', 'paid')
            ->select('user_id', DB::raw('SUM(CASE WHEN total - shipping_fee > 0 THEN total - shipping_fee ELSE 0 END) as spend'))
            ->groupBy('user_id')
            ->get();

        foreach ($spendByUser as $row) {
            DB::table('loyalty_accounts')
                ->where('user_id', (int) $row->user_id)
                ->update(['lifetime_spend' => (int) $row->spend]);
        }
    }

    public function down(): void
    {
        Schema::table('loyalty_transactions', function (Blueprint $table) {
            $table->dropUnique('loyalty_source_unique');
            $table->dropColumn(['source', 'source_id', 'spend_amount']);
        });

        Schema::table('loyalty_accounts', function (Blueprint $table) {
            $table->dropColumn('lifetime_spend');
        });
    }
};
