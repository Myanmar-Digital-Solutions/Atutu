<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Job postings can be published on behalf of a business profile, while
 * personal postings keep using the user employer only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('job_postings') || Schema::hasColumn('job_postings', 'business_id')) {
            return;
        }

        Schema::table('job_postings', function (Blueprint $table): void {
            $table->foreignId('business_id')
                ->nullable()
                ->after('user_id')
                ->constrained('businesses')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('job_postings', 'business_id')) {
            return;
        }

        Schema::table('job_postings', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('business_id');
        });
    }
};
