<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Splits the platform's money in two: the wallet rails keep ATT, everything a
 * customer browses is quoted in Myanmar Kyat (MMK, displayed as "Ks").
 *
 * It is a relabelling, not a revaluation. ATT and MMK are both whole-unit
 * currencies held at one for one, so a Kyat price still deducts the same
 * integer from an ATT wallet and no amount in this migration changes.
 *
 * Money the platform holds stays ATT and is never touched here: wallets and
 * wallet transactions, payments and settlements, bill payments, the system
 * ledger and its reconciliations, savings plans and accounts, Mingalarpar
 * cards, redemptions and savings transactions, income profiles, referral share
 * rewards, music tips and royalties, the life simulation, and the currency
 * registry itself.
 */
return new class extends Migration
{
    private const FROM = 'ATT';

    private const TO = 'MMK';

    /**
     * Columns that store the currency a customer is charged in.
     *
     * @var array<string, list<string>>
     */
    private const PRICE_COLUMNS = [
        'products' => ['currency'],
        'orders' => ['currency'],
        'vendor_orders' => ['currency'],
        'job_postings' => ['currency'],
        'job_candidate_profiles' => ['currency'],
        'job_teams' => ['currency'],
        'job_team_engagements' => ['currency'],
        'job_team_earnings' => ['currency'],
        'hire_bids' => ['currency'],
        'hire_offers' => ['currency'],
        'hire_profiles' => ['currency'],
        'hire_invoices' => ['currency'],
        'hire_job_sessions' => ['currency'],
        'hire_service_requests' => ['currency'],
        'courses' => ['currency'],
        'course_enrollments' => ['currency'],
        'marketplace_listings' => ['currency'],
        'marketplace_offers' => ['currency'],
        'pointbid_auctions' => ['currency'],
        'pointbid_hidden_price_entries' => ['currency'],
        'pointbid_private_offers' => ['currency'],
        'pointbid_private_transactions' => ['currency'],
        'taxi_rides' => ['currency'],
        'taxi_quotes' => ['currency'],
        'taxi_fixed_routes' => ['currency'],
        'taxi_vehicle_types' => ['currency'],
        'taxi_ride_counters' => ['currency'],
        'deliveries' => ['currency'],
        'booking_properties' => ['currency'],
        'booking_events' => ['currency'],
        'booking_stays' => ['currency'],
        'booking_ticket_orders' => ['currency'],
        'cinema_venues' => ['currency'],
        'cinema_showtimes' => ['currency'],
        'cinema_orders' => ['currency'],
        'dining_venues' => ['currency'],
        'dining_reservations' => ['currency'],
        'tours' => ['currency'],
        'tour_bookings' => ['currency'],
        'wellness_venues' => ['currency'],
        'wellness_appointments' => ['currency'],
        'donations' => ['currency'],
        'donation_campaigns' => ['currency'],
        'donation_recurring_plans' => ['currency'],
        'membership_plans' => ['currency'],
        'membership_subscriptions' => ['currency'],
        'businesses' => ['currency'],
        'business_addons' => ['currency'],
        'business_addon_purchases' => ['currency'],
        'business_plans' => ['currency'],
        'business_subscriptions' => ['currency'],
        'suite_workspaces' => ['currency'],
        'crm_deals' => ['currency'],
        'crm_leads' => ['currency'],
        'accounting_accounts' => ['currency'],
        'accounting_bank_accounts' => ['currency'],
        'accounting_documents' => ['currency'],
        'accounting_parties' => ['currency'],
        'lost_found_posts' => ['reward_currency'],
        'lost_found_claims' => ['reward_currency'],
        'mingalarpar_offers' => ['currency'],
        'mingalarpar_tiers' => ['currency'],
        'trade_products' => ['currency'],
        'trade_product_tiers' => ['currency'],
        'trade_listings' => ['currency'],
        'trade_contracts' => ['currency'],
        'trade_orders' => ['currency'],
        'trade_quotes' => ['currency'],
        'trade_rfqs' => ['currency'],
        'trade_tenders' => ['currency'],
        'trade_tender_bids' => ['currency'],
        'trade_sample_requests' => ['currency'],
        'trade_negotiation_offers' => ['currency'],
        'trade_inspections' => ['currency'],
        'trade_inspection_providers' => ['currency'],
        'trade_g2g_agreements' => ['currency'],
        'trade_escrow_holds' => ['currency'],
    ];

    /**
     * Copy that quotes a price in words. Only standalone currency tokens are
     * rewritten, so names such as "Mega Mobile King (ATT)" are left alone when
     * they sit in a price table this migration does not visit.
     *
     * @var array<string, list<string>>
     */
    private const PROSE_COLUMNS = [
        'job_postings' => ['description'],
        'hire_bids' => ['message'],
        'delivery_events' => ['note'],
    ];

    public function up(): void
    {
        $this->registerKyat();
        $this->pointMyanmarMarketAtKyat();
        $this->repriceRows();
        $this->repriceDefaults();
        $this->repriceProse();
    }

    public function down(): void
    {
        $this->flipRows(self::TO, self::FROM);
        $this->flipDefaults(self::TO, self::FROM);
        $this->flipProse('Ks', self::FROM);
    }

    /**
     * The registry needs both codes present: ATT for the wallet, MMK for the
     * shelf. Rates are added at parity so any conversion between them is a
     * no-op, matching the one-for-one settlement rule.
     *
     * An empty registry means the schema was just rebuilt, and the seeders
     * already carry both the currency and its parity rates, so this only
     * repairs a database that was seeded before the split.
     */
    private function registerKyat(): void
    {
        if (
            Schema::hasTable('currencies')
            && DB::table('currencies')->count() > 0
            && ! DB::table('currencies')->where('code', self::TO)->exists()
        ) {
            DB::table('currencies')->insert([
                'code' => self::TO,
                'name' => 'Myanmar Kyat',
                'symbol' => 'Ks',
                'minor_units' => 0,
                'is_active' => true,
                'position' => (int) DB::table('currencies')->max('position') + 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if (! Schema::hasTable('exchange_rates') || DB::table('exchange_rates')->count() === 0) {
            return;
        }

        foreach ([[self::FROM, self::TO], [self::TO, self::FROM]] as [$base, $quote]) {
            if (DB::table('exchange_rates')->where('base_currency', $base)->where('quote_currency', $quote)->exists()) {
                continue;
            }

            DB::table('exchange_rates')->insert([
                'base_currency' => $base,
                'quote_currency' => $quote,
                'rate' => '1.0000000000',
                'effective_at' => now(),
                'source' => 'parity',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function pointMyanmarMarketAtKyat(): void
    {
        if (Schema::hasTable('countries')) {
            DB::table('countries')->where('code', 'MM')->update(['currency_code' => self::TO]);
        }
    }

    private function repriceRows(): void
    {
        $this->flipRows(self::FROM, self::TO);
    }

    /**
     * Column defaults still spelling ATT would write the wallet code back onto
     * every price row inserted without one. SQLite cannot alter a default;
     * there the schema is rebuilt from the corrected migrations instead.
     */
    private function repriceDefaults(): void
    {
        $this->flipDefaults(self::FROM, self::TO);
    }

    private function flipRows(string $from, string $to): void
    {
        foreach (self::PRICE_COLUMNS as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach ($columns as $column) {
                if (Schema::hasColumn($table, $column)) {
                    DB::table($table)->where($column, $from)->update([$column => $to]);
                }
            }
        }
    }

    private function flipDefaults(string $from, string $to): void
    {
        // SQLite has no ALTER COLUMN ... SET DEFAULT. A test or rebuilt schema
        // comes from the create-table migrations, which already carry the code
        // the code writes, so there is nothing here to repair.
        if (DB::connection()->getDriverName() === 'sqlite') {
            return;
        }

        $grammar = DB::getQueryGrammar();

        foreach (self::PRICE_COLUMNS as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach (Schema::getColumns($table) as $column) {
                $name = (string) $column['name'];

                if (
                    ! in_array($name, $columns, true)
                    || trim((string) $column['default'], "'\"") !== $from
                ) {
                    continue;
                }

                DB::statement(
                    'ALTER TABLE '.$grammar->wrapTable($table)
                    .' ALTER COLUMN '.$grammar->wrap($name)
                    .' SET DEFAULT '.DB::connection()->escape($to)
                );
            }
        }
    }

    private function repriceProse(): void
    {
        $this->flipProse(self::FROM, 'Ks');
    }

    private function flipProse(string $from, string $to): void
    {
        foreach (self::PROSE_COLUMNS as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    continue;
                }

                $rows = DB::table($table)
                    ->select(['id', $column])
                    ->where($column, 'like', '%'.$from.'%')
                    ->get();

                foreach ($rows as $row) {
                    $value = (string) preg_replace(
                        '/(?<![A-Za-z0-9])'.preg_quote($from, '/').'(?![A-Za-z0-9])/',
                        $to,
                        (string) $row->{$column},
                    );

                    if ($value !== $row->{$column}) {
                        DB::table($table)->where('id', $row->id)->update([$column => $value]);
                    }
                }
            }
        }
    }
};
