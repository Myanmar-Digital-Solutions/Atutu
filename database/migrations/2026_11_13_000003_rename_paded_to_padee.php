<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const OLD = 'Paded counting, Dhamma books, talks, videos and guided practice.';

    private const NEW = 'Padee counting, Dhamma books, talks, videos and guided practice.';

    public function up(): void
    {
        DB::table('mini_apps')
            ->where('slug', 'mindfulness')
            ->where('description', self::OLD)
            ->update(['description' => self::NEW]);
    }

    public function down(): void
    {
        DB::table('mini_apps')
            ->where('slug', 'mindfulness')
            ->where('description', self::NEW)
            ->update(['description' => self::OLD]);
    }
};
