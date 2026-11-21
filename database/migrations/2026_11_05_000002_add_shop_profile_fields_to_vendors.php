<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            $table->string('address', 255)->nullable();
            $table->string('city', 120)->nullable();
            $table->string('payout_method', 30)->nullable();
            $table->string('payout_account_name', 120)->nullable();
            $table->string('payout_account_number', 60)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            $table->dropColumn([
                'address',
                'city',
                'payout_method',
                'payout_account_name',
                'payout_account_number',
            ]);
        });
    }
};
