<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Make the directory counters that the launcher and home screen run on every
 * load index-only. Counting active places needs deleted_at, which the original
 * (is_active, category) index does not carry, so each count fell back to a
 * clustered-index lookup per matched row. On a table larger than the InnoDB
 * buffer pool that turned a two-millisecond count into ~150 ms.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->index(['is_active', 'deleted_at'], 'businesses_active_deleted_at_index');
            $table->index(['is_active', 'category', 'deleted_at'], 'businesses_active_category_deleted_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropIndex('businesses_active_deleted_at_index');
            $table->dropIndex('businesses_active_category_deleted_at_index');
        });
    }
};
