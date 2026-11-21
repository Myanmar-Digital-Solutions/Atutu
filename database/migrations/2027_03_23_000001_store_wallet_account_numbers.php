<?php

use App\Modules\Wallet\Models\Wallet;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A wallet number used to be its row id printed as `ATU-00000006`, which told
 * anyone holding one how many members the platform had and let them read the
 * next number off the same list. Numbers are now stored values: sixteen random
 * digits that say nothing about the wallet behind them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wallets', function (Blueprint $table) {
            $table->string('account_number', Wallet::NUMBER_LENGTH)->nullable()->unique()->after('id');
        });

        $this->issueNumbers();
    }

    public function down(): void
    {
        Schema::table('wallets', function (Blueprint $table) {
            $table->dropUnique(['account_number']);
            $table->dropColumn('account_number');
        });
    }

    /**
     * Wallets created before this column arrived are numbered here, so an
     * existing member keeps a usable number instead of an empty one. Every
     * wallet gets a new value; the `ATU-` numbers members were given before
     * are gone, and transfers resolve by username or phone as well.
     */
    private function issueNumbers(): void
    {
        DB::table('wallets')
            ->whereNull('account_number')
            ->orderBy('id')
            ->pluck('id')
            ->each(function (int $id): void {
                DB::table('wallets')->where('id', $id)->update([
                    'account_number' => Wallet::issueAccountNumber(),
                ]);
            });
    }
};
