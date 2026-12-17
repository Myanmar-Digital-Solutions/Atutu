<?php

use App\Modules\MiniApps\Support\MiniAppPalette;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The accent each module wore before the current palette. Only rows still
     * on that seed colour move, so an admin-tuned or custom tile keeps its own.
     *
     * @var array<string, string>
     */
    private array $previousColors = [
        'wallet' => '#0F766E',
        'shop' => '#FF6B6B',
        'music' => '#E11D48',
        'restaurants' => '#FF9F43',
        'promotions' => '#EE5A24',
        'nearby' => '#1ABC9C',
        'businesses' => '#4A69BD',
        'locations' => '#9B59B6',
        'bus-guide' => '#2D9CDB',
        'coupons' => '#0EA5E9',
        'membership' => '#6D28D9',
        'mingalarpar' => '#B91C1C',
        'rewards' => '#D97706',
        'red-packet' => '#E23A3A',
        'donation' => '#15803D',
        'jobs' => '#0B6BCB',
        'trade' => '#047857',
        'marketplace' => '#DB2777',
        'advertise' => '#C2410C',
        'learning' => '#A435F0',
        'mindfulness' => '#4D7C0F',
        'taxi' => '#F5A623',
        'stays' => '#0E7490',
        'events' => '#C026D3',
        'dining' => '#D9480F',
        'cinema' => '#9333EA',
        'wellness' => '#65A30D',
        'bills' => '#1E3A8A',
        'weather' => '#0284C7',
        'delivery' => '#0D9488',
        'dictionary' => '#8B5CF6',
        'market-prices' => '#A16207',
        'moments' => '#07C160',
        'trip-alerts' => '#0891B2',
        'lost-found' => '#9A3412',
        'public-services' => '#B45309',
        'income' => '#B7791F',
        'go' => '#9D174D',
        'resell' => '#4A044E',
        'flight-radar' => '#0C4A6E',
        'awards' => '#EAB308',
        'live' => '#E8112D',
        'shorts' => '#111827',
        'games' => '#12B886',
        'suite' => '#1D4ED8',
        'legal' => '#312E81',
    ];

    public function up(): void
    {
        foreach ($this->moves() as $slug => [$previous, $current]) {
            DB::table('mini_apps')
                ->where('slug', $slug)
                ->whereRaw('UPPER(`color`) = ?', [$previous])
                ->update(['color' => $current]);
        }
    }

    public function down(): void
    {
        foreach ($this->moves() as $slug => [$previous, $current]) {
            DB::table('mini_apps')
                ->where('slug', $slug)
                ->whereRaw('UPPER(`color`) = ?', [$current])
                ->update(['color' => $previous]);
        }
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    private function moves(): array
    {
        $moves = [];

        foreach ($this->previousColors as $slug => $previous) {
            $current = MiniAppPalette::color($slug);
            $previous = strtoupper($previous);

            if ($current === null || $previous === $current) {
                continue;
            }

            $moves[$slug] = [$previous, $current];
        }

        return $moves;
    }
};
