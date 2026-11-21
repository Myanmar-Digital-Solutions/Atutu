<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('job_postings', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('id')
                ->constrained()
                ->nullOnDelete();
            $table->unsignedBigInteger('fee_paid')->default(0)->after('is_active');
            $table->foreignId('payment_id')->nullable()->after('fee_paid')
                ->constrained('payments')
                ->nullOnDelete();

            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('job_postings', function (Blueprint $table) {
            $table->dropForeign(['payment_id']);
            $table->dropForeign(['user_id']);
            $table->dropIndex(['user_id', 'created_at']);
            $table->dropColumn(['user_id', 'fee_paid', 'payment_id']);
        });
    }
};
