<?php

namespace Database\Seeders;

use App\Modules\Users\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call(CurrencySeeder::class);
        $this->call(MarketsSeeder::class);
        $this->call(ExchangeRateSeeder::class);
        $this->call(AdminSeeder::class);
        $this->call(SavingsPlansSeeder::class);
        $this->call(MiniAppsSeeder::class);
        $this->call(BillProvidersSeeder::class);
        $this->call(BusRoutesSeeder::class);
        $this->call(BusinessAccountsSeeder::class);
        $this->call(MingalarparSeeder::class);
        $this->call(MingalarparMarketSeeder::class);
        $this->call(TaxiSeeder::class);
        $this->call(DictionarySeeder::class);
        $this->call(PublicServicesSeeder::class);
        $this->call(CalendarHolidaySeeder::class);
        $this->call(MarketPricesSeeder::class);
        $this->call(MindfulnessSeeder::class);
        $this->call(ExpoSeeder::class);
        $this->call(MateSeeder::class);
        $this->call(RewardsProgramSeeder::class);

        if (! app()->environment('local')) {
            return;
        }

        $this->call(ShopCatalogSeeder::class);
        $this->call(CommerceSeeder::class);
        $this->call(CommerceFlowSeeder::class);
        $this->call(DonationsSeeder::class);
        $this->call(JobsSeeder::class);
        $this->call(TradeSeeder::class);
        $this->call(TradeFlowSeeder::class);
        $this->call(MarketplaceSeeder::class);
        $this->call(LearningSeeder::class);

        $demoUsers = [
            ['phone' => '+959100000001', 'name' => 'Aung Aung', 'username' => 'aung'],
            ['phone' => '+959100000002', 'name' => 'Su Su', 'username' => 'su'],
        ];

        foreach ($demoUsers as $demo) {
            $user = User::query()->byPhone($demo['phone'])->first();

            if ($user === null) {
                $user = User::query()->create([
                    'phone' => $demo['phone'],
                    'name' => $demo['name'],
                ]);
            }

            if ($user->username === null && ! User::query()->byUsername($demo['username'])->exists()) {
                $user->forceFill(['username' => $demo['username']])->save();
            }
        }

        $this->call(BooksLibrarySeeder::class);
        $this->call(EBooksSeeder::class);
        $this->call(DeviceSeeder::class);
        $this->call(DeliverySeeder::class);
        $this->call(BookingsSeeder::class);
        $this->call(AwardsSeeder::class);
        $this->call(LiveSeeder::class);
        $this->call(ShortsSeeder::class);
        $this->call(GamesSeeder::class);
        $this->call(DiningSeeder::class);
        $this->call(CinemaSeeder::class);
        $this->call(TourSeeder::class);
        $this->call(WellnessSeeder::class);
        $this->call(HledanMarketSeeder::class);
        $this->call(HarvestSourceSeeder::class);
        $this->call(LegalSeeder::class);
    }
}
