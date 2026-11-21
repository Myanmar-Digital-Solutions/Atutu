<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('media_scans')) {
            return;
        }

        Schema::create('media_scans', function (Blueprint $table) {
            $table->id();
            $table->string('disk', 40);
            $table->string('path', 500);
            $table->string('status', 20)->default('pending');
            $table->string('signature', 255)->nullable();
            $table->string('scanner', 40)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            // DATETIME (not TIMESTAMP) to avoid MariaDB strict-mode zero-date
            // defaults on nullable timing columns.
            $table->dateTime('scanned_at')->nullable();
            $table->timestamps();

            $table->index('status', 'media_scans_status_index');
            $table->index('disk', 'media_scans_disk_index');
        });
    }

    public function down(): void
    {
        // Additive-only: scan history is never dropped on rollback.
    }
};
