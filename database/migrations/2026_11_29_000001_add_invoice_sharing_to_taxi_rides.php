<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('taxi_rides', function (Blueprint $table) {
            $table->string('invoice_token', 48)->nullable()->unique();
            $table->string('invoice_shared_by', 12)->nullable();
            $table->timestamp('invoice_shared_at')->nullable();
            $table->timestamp('invoice_expires_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('taxi_rides', function (Blueprint $table) {
            $table->dropUnique(['invoice_token']);
            $table->dropColumn([
                'invoice_token',
                'invoice_shared_by',
                'invoice_shared_at',
                'invoice_expires_at',
            ]);
        });
    }
};
