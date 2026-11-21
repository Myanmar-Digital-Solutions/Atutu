<?php

use App\Modules\MiniApps\Support\MiniAppPalette;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Legacy seed colours that were shared by more than one module. Only rows
     * still using that exact default are rewritten, so admin-tuned colours and
     * custom apps are left untouched.
     *
     * @var array<string, string>
     */
    private array $legacyDefaults = [
        'books' => '#0F766E',
        'trade' => '#0F766E',
        'delivery' => '#0F766E',
        'membership' => '#7C3AED',
        'dictionary' => '#7C3AED',
        'mindfulness' => '#7C3AED',
        'events' => '#DB2777',
        'advertise' => '#F59E0B',
        'market-prices' => '#F59E0B',
        'bills' => '#0E7490',
        'donation' => '#16A085',
        'trip-alerts' => '#0EA5E9',
    ];

    public function up(): void
    {
        foreach ($this->legacyDefaults as $slug => $legacy) {
            $color = MiniAppPalette::color($slug);

            if ($color === null || $color === $legacy) {
                continue;
            }

            DB::table('mini_apps')
                ->where('slug', $slug)
                ->where('color', $legacy)
                ->update(['color' => $color]);
        }
    }

    public function down(): void
    {
        foreach ($this->legacyDefaults as $slug => $legacy) {
            $color = MiniAppPalette::color($slug);

            if ($color === null || $color === $legacy) {
                continue;
            }

            DB::table('mini_apps')
                ->where('slug', $slug)
                ->where('color', $color)
                ->update(['color' => $legacy]);
        }
    }
};
