<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('contributor_id')->nullable()->after('vendor_id')
                ->constrained('users')->nullOnDelete();
            $table->string('submission_status', 20)->nullable()->after('is_featured')->index();
            $table->timestamp('submitted_at')->nullable()->after('submission_status');
            $table->timestamp('reviewed_at')->nullable()->after('submitted_at');
            $table->foreignId('reviewed_by')->nullable()->after('reviewed_at')
                ->constrained('users')->nullOnDelete();
            $table->string('review_note', 500)->nullable()->after('reviewed_by');
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->foreignId('contributor_id')->nullable()->after('vendor_id')
                ->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('contributor_id');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn(['review_note', 'reviewed_at', 'submitted_at', 'submission_status']);
            $table->dropConstrainedForeignId('contributor_id');
        });
    }
};
