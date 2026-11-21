<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('job_applications') || Schema::hasColumn('job_applications', 'employer_viewed_at')) {
            return;
        }

        Schema::table('job_applications', function (Blueprint $table): void {
            $table->timestamp('employer_viewed_at')->nullable()->after('withdrawn_at');
            $table->index(['job_posting_id', 'employer_viewed_at']);
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('job_applications', 'employer_viewed_at')) {
            return;
        }

        Schema::table('job_applications', function (Blueprint $table): void {
            $table->dropIndex(['job_posting_id', 'employer_viewed_at']);
            $table->dropColumn('employer_viewed_at');
        });
    }
};
