<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mingalarpar_market_redemptions', function (Blueprint $table) {
            $table->string('bill_proof_path', 255)->nullable()->after('bill_amount');
            $table->timestamp('bill_submitted_at')->nullable()->after('bill_proof_path');
            $table->timestamp('bill_reviewed_at')->nullable()->after('bill_submitted_at');
            $table->foreignId('bill_reviewed_by')->nullable()->after('bill_reviewed_at')
                ->constrained('users')->nullOnDelete();
            $table->string('bill_review_note', 255)->nullable()->after('bill_reviewed_by');
        });
    }

    public function down(): void
    {
        Schema::table('mingalarpar_market_redemptions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bill_reviewed_by');
            $table->dropColumn([
                'bill_proof_path',
                'bill_submitted_at',
                'bill_reviewed_at',
                'bill_review_note',
            ]);
        });
    }
};
