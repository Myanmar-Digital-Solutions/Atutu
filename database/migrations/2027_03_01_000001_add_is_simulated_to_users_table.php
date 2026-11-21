<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Marks an account the simulation engine owns. Member-facing surfaces
            // show these people; platform metrics can exclude them.
            $table->boolean('is_simulated')->default(false)->after('account_type');
            $table->index(['is_simulated', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['is_simulated', 'created_at']);
            $table->dropColumn('is_simulated');
        });
    }
};
