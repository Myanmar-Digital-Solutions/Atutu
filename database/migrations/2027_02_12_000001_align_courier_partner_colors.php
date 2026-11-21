<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Courier tiles are painted with the partner's own colour, so a partner left
     * on a seeded default should not wear another module's accent. Only rows still
     * holding that exact default move; anything an operator picked stays put.
     *
     * @var array<string, string>
     */
    private array $legacyDefaults = [
        '#0F766E' => '#0D9488',
        '#B45309' => '#F59E0B',
    ];

    public function up(): void
    {
        foreach ($this->legacyDefaults as $legacy => $color) {
            DB::table('courier_partners')
                ->whereRaw('UPPER(color) = ?', [$legacy])
                ->update(['color' => $color]);
        }
    }

    public function down(): void
    {
        foreach ($this->legacyDefaults as $legacy => $color) {
            DB::table('courier_partners')
                ->whereRaw('UPPER(color) = ?', [$color])
                ->update(['color' => $legacy]);
        }
    }
};
