<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The profession picker already existed when Earner was introduced, so fresh
 * installs get the row from the create migration and existing databases get it
 * here. Profiles and service requests link to professions by code.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('hire_professions')) {
            return;
        }

        if (DB::table('hire_professions')->where('code', 'earner')->exists()) {
            return;
        }

        DB::table('hire_professions')->insert([
            'code' => 'earner',
            'name_en' => 'Earner',
            'name_mm' => 'ဝင်ငွေရှာသူ',
            'icon' => 'work',
            'group' => 'work',
            'description' => 'People who earn through gigs, jobs and services.',
            'requires_license' => false,
            'commission_bps' => null,
            'sort_order' => 175,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        if (Schema::hasTable('hire_professions')) {
            DB::table('hire_professions')->where('code', 'earner')->delete();
        }
    }
};
