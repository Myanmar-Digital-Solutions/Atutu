<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A member review is the only business rating a real person stands behind, so an
 * admin needs to be able to pull one without destroying what it says: the sentence
 * is the evidence for why it was pulled. Soft-deleting instead is not an option
 * here — (business_id, user_id) is unique, so a removed row would lock that member
 * out of ever reviewing the business again.
 *
 * `is_hidden` is therefore a flag on a row that keeps existing. The member keeps
 * their single slot and can still edit the text they can see, but nothing hidden
 * reaches `reviews()`, which is the relation every member-facing aggregate reads.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_reviews', function (Blueprint $table): void {
            $table->boolean('is_hidden')->default(false)->after('comment');
            $table->string('hidden_reason', 255)->nullable()->after('is_hidden');
            $table->foreignId('hidden_by')->nullable()->constrained('users')->nullOnDelete()->after('hidden_reason');
            $table->timestamp('hidden_at')->nullable()->after('hidden_by');
        });
    }

    public function down(): void
    {
        Schema::table('business_reviews', function (Blueprint $table): void {
            $table->dropForeign(['hidden_by']);
            $table->dropColumn(['is_hidden', 'hidden_reason', 'hidden_by', 'hidden_at']);
        });
    }
};
