<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('job_team_engagements') || Schema::hasColumn('job_team_engagements', 'job_application_id')) {
            return;
        }

        Schema::table('job_team_engagements', function (Blueprint $table): void {
            $table->foreignId('job_application_id')
                ->nullable()
                ->after('hire_bid_id')
                ->constrained('job_applications')
                ->nullOnDelete();
        });

        // Older crew applications stored the link inside metadata; promote it.
        DB::table('job_team_engagements')
            ->whereNotNull('metadata')
            ->select(['id', 'metadata'])
            ->orderBy('id')
            ->chunk(200, function ($rows): void {
                foreach ($rows as $row) {
                    $metadata = json_decode((string) $row->metadata, true);
                    $applicationId = is_array($metadata) ? ($metadata['job_application_id'] ?? null) : null;

                    if ($applicationId !== null) {
                        DB::table('job_team_engagements')
                            ->where('id', $row->id)
                            ->update(['job_application_id' => (int) $applicationId]);
                    }
                }
            });
    }

    public function down(): void
    {
        if (! Schema::hasTable('job_team_engagements') || ! Schema::hasColumn('job_team_engagements', 'job_application_id')) {
            return;
        }

        Schema::table('job_team_engagements', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('job_application_id');
        });
    }
};
