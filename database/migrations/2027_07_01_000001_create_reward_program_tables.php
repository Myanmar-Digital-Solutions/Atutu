<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * City Rewards is a shopping loyalty programme, not a points counter. A member earns
 * at a supermarket, a hypermarket, a bakery, a bookshop or a baby club, pays with
 * points or City Cash at the till, tops up a phone, sends a gift, and holds one card
 * that works in the app and on paper. The Shop's `coupons` table cannot carry any of
 * that: a coupon is a checkout discount bound to one order, and `coupon_redemptions`
 * requires an order_id. So this vertical owns the programme half — who earns it, where,
 * how long the points live, and what they can be spent on — and reads the point
 * balance from the loyalty ledger Memberships already keeps.
 *
 * `reward_merchants` is the brand family (City Mart, Ocean, City Care, Seasons, City
 * Books & Music, Safari, City Baby Club) and `reward_outlets` the participating store.
 * Earn rates live on the merchant row so one brand can pay differently from another
 * without a config edit, and fall back to `config('atutu.loyalty')` when null.
 *
 * `reward_earnings` is the in-store purchase a staff member records against a
 * member's card. The app never sees a till receipt, so earning at a physical
 * outlet is an admin action; the receipt reference is unique per member, which is
 * what makes a retried award safe, and the row is the audit trail behind the batch.
 *
 * `reward_point_batches` is the expiry ledger. Points expire "after a year at the end
 * of the equivalent month in which they were earned", which is a property of each earn,
 * not of the balance — a single `points_balance` column cannot say which December the
 * points came from. Each earn writes an open batch with its own `expires_at`, spends
 * are consumed first-in-first-out against those batches, and `rewards:expire-points`
 * closes the ones whose month has passed. `loyalty_transactions` stays the audit trail;
 * a batch may point at the transaction that opened it.
 *
 * `reward_vouchers` are the one-time, dated rewards a member holds. `one_time` is
 * true for every row today because the programme issues single-use vouchers, and the
 * column stays so a future multi-use campaign does not need a second table. A voucher
 * is scoped to a merchant (or the whole network when null), carries either a kyat
 * value or a points value, and records where and when it was redeemed.
 *
 * `reward_city_cash_accounts` + `reward_city_cash_ledgers` are the City Gift balance.
 * City Cash is kyat held by the programme, credited when points are redeemed as a cash
 * equivalent and spent on gifts and airtime. It is deliberately not the ATT wallet:
 * no wallet debit means no ledger reason, no MoneyBridge pairing and no settlement
 * registration, and the balance can never be confused with money the platform holds
 * for a merchant.
 *
 * `reward_gifts` is the City Gift catalogue and `reward_telco_operators` +
 * `reward_telco_topups` the mobile top-up lane. Operators are rows rather than config
 * because a new telco is a catalogue change an admin makes, not a deploy.
 *
 * `reward_member_cards` is the physical card. The number is issued once and can be
 * suspended or replaced, which is why it points at itself rather than storing a
 * status history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reward_merchants', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 60)->unique();
            $table->string('name', 120);
            $table->string('name_my', 160)->nullable();
            // supermarket | hypermarket | marketplace | health_beauty | bakery_cafe | books_music | baby_club | other
            $table->string('kind', 24)->default('other');
            $table->string('summary', 500)->nullable();
            $table->string('summary_my', 500)->nullable();
            /*
             * Earn rate overrides. Null inherits `atutu.loyalty.earn_amount` and
             * `atutu.loyalty.points_per_amount`, so a brand only stores what differs.
             */
            $table->unsignedBigInteger('earn_amount')->nullable();
            $table->unsignedSmallInteger('points_per_amount')->nullable();
            // Standing member discount this brand gives card holders, percent off.
            $table->unsignedTinyInteger('discount_percent')->nullable();
            $table->boolean('redeem_enabled')->default(true);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('position')->default(0);
            $table->string('logo_path', 320)->nullable();
            $table->timestamps();

            $table->index(['is_active', 'position']);
        });

        Schema::create('reward_outlets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('merchant_id')->constrained('reward_merchants')->cascadeOnDelete();
            $table->string('name', 160);
            $table->string('name_my', 200)->nullable();
            $table->string('city', 80)->nullable();
            $table->string('address', 320)->nullable();
            $table->string('phone', 40)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->index(['merchant_id', 'is_active']);
        });

        Schema::create('reward_member_cards', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('card_number', 24)->unique();
            // active | suspended | replaced | revoked
            $table->string('status', 12)->default('active');
            $table->string('qr_payload', 320)->nullable();
            $table->foreignId('replaced_by_id')->nullable()->constrained('reward_member_cards')->nullOnDelete();
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });

        Schema::create('reward_earnings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('merchant_id')->nullable()->constrained('reward_merchants')->nullOnDelete();
            $table->foreignId('outlet_id')->nullable()->constrained('reward_outlets')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('amount');
            $table->unsignedInteger('points');
            // The receipt or till reference. Unique per member, so a retried award
            // cannot mint points twice.
            $table->string('source_reference', 60);
            $table->string('note', 255)->nullable();
            // `useCurrent()` for the same reason as the batch table: left implicit, the
            // first TIMESTAMP carries `ON UPDATE CURRENT_TIMESTAMP` and a later status
            // change on the row would rewrite when the points were earned.
            $table->timestamp('earned_at')->useCurrent();
            $table->timestamps();

            $table->unique(['user_id', 'source_reference']);
            $table->index(['merchant_id', 'earned_at']);
        });

        Schema::create('reward_point_batches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('loyalty_transaction_id')->nullable()->constrained('loyalty_transactions')->nullOnDelete();
            $table->foreignId('merchant_id')->nullable()->constrained('reward_merchants')->nullOnDelete();
            $table->string('source', 30);
            $table->unsignedInteger('original_points');
            $table->unsignedInteger('points');
            // MariaDB hands the first TIMESTAMP column an implicit
            // `ON UPDATE CURRENT_TIMESTAMP`, which would slide `earned_at` forward on
            // every spend drawn against the batch.
            $table->timestamp('earned_at')->useCurrent();
            // End of the month one year after `earned_at`; the programme's expiry rule.
            // Stated explicitly because a second NOT NULL TIMESTAMP would otherwise take
            // an implicit `0000-00-00 00:00:00`, which strict mode rejects with 1067 —
            // the reason this table refused to build on MariaDB while SQLite accepted it.
            $table->timestamp('expires_at')->useCurrent();
            // open | exhausted | expired | written_off
            $table->string('status', 12)->default('open');
            $table->timestamp('consumed_at')->nullable();
            $table->timestamp('expired_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status', 'expires_at']);
            $table->index(['status', 'expires_at']);
        });

        Schema::create('reward_vouchers', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 32)->unique();
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->foreignId('merchant_id')->nullable()->constrained('reward_merchants')->nullOnDelete();
            $table->foreignId('outlet_id')->nullable()->constrained('reward_outlets')->nullOnDelete();
            // discount | cash | gift | free_item
            $table->string('kind', 16)->default('discount');
            $table->string('title', 160);
            $table->string('title_my', 200)->nullable();
            $table->string('body', 500)->nullable();
            $table->unsignedBigInteger('value_amount')->nullable();
            $table->unsignedInteger('value_points')->nullable();
            $table->unsignedInteger('points_cost')->nullable();
            $table->unsignedBigInteger('min_spend')->default(0);
            $table->boolean('one_time')->default(true);
            // issued | redeemed | expired | cancelled
            $table->string('status', 12)->default('issued');
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('redeemed_at')->nullable();
            $table->foreignId('redeemed_outlet_id')->nullable()->constrained('reward_outlets')->nullOnDelete();
            // Shop's orders table owns checkout; the voucher records the order id without a foreign key so a deleted order never deletes a reward.
            $table->unsignedBigInteger('redeemed_order_id')->nullable();
            // admin | system | points_redemption | gift | promotion
            $table->string('issued_by', 24)->default('system');
            $table->string('source_reference', 60)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status', 'expires_at']);
            $table->index(['merchant_id', 'status']);
        });

        Schema::create('reward_city_cash_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->bigInteger('balance')->default(0);
            $table->string('currency', 8)->default('MMK');
            $table->bigInteger('lifetime_credit')->default(0);
            $table->bigInteger('lifetime_debit')->default(0);
            $table->timestamps();
        });

        Schema::create('reward_city_cash_ledgers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('account_id')->constrained('reward_city_cash_accounts')->cascadeOnDelete();
            // credit | debit
            $table->string('direction', 8);
            $table->bigInteger('amount');
            $table->string('reason', 30);
            $table->string('reference_type', 40)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('note', 255)->nullable();
            $table->bigInteger('balance_after');
            $table->timestamps();

            $table->index(['account_id', 'created_at']);
            $table->index('reason');
        });

        Schema::create('reward_gifts', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 60)->unique();
            $table->string('name', 160);
            $table->string('name_my', 200)->nullable();
            // gift_card | donation | voucher | airtime
            $table->string('kind', 16)->default('gift_card');
            $table->string('description', 500)->nullable();
            $table->string('description_my', 500)->nullable();
            $table->unsignedBigInteger('price_amount')->nullable();
            $table->unsignedInteger('price_points')->nullable();
            $table->unsignedBigInteger('min_amount')->default(0);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->index(['is_active', 'position']);
        });

        Schema::create('reward_telco_operators', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 40)->unique();
            $table->string('name', 80);
            $table->string('name_my', 120)->nullable();
            /** @var list<int> kyat denominations the operator accepts */
            $table->json('denominations')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->index(['is_active', 'position']);
        });

        Schema::create('reward_telco_topups', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('operator_id')->constrained('reward_telco_operators')->cascadeOnDelete();
            $table->string('phone', 24);
            $table->bigInteger('amount');
            // points | city_cash
            $table->string('paid_with', 12)->default('city_cash');
            $table->unsignedInteger('points_spent')->nullable();
            $table->bigInteger('city_cash_spent')->nullable();
            // pending | delivered | failed
            $table->string('status', 12)->default('pending');
            $table->string('delivery_reference', 80)->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reward_telco_topups');
        Schema::dropIfExists('reward_telco_operators');
        Schema::dropIfExists('reward_gifts');
        Schema::dropIfExists('reward_city_cash_ledgers');
        Schema::dropIfExists('reward_city_cash_accounts');
        Schema::dropIfExists('reward_vouchers');
        Schema::dropIfExists('reward_point_batches');
        Schema::dropIfExists('reward_earnings');
        Schema::dropIfExists('reward_member_cards');
        Schema::dropIfExists('reward_outlets');
        Schema::dropIfExists('reward_merchants');
    }
};