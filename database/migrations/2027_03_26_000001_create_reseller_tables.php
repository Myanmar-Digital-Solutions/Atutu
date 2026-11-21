<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Resellers are members who sell another shop's product for a cut. A vendor
 * opens a product to the programme, a member takes a share link, and a sale
 * made through that link pays the member out of the vendor's own share — so
 * the platform fee and the buyer's total never move.
 *
 * `reseller_earnings` is the idempotency and audit record for that cut, in the
 * same shape as a royalty split: one row per order item per reseller.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('reseller_programs')) {
            Schema::create('reseller_programs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('vendor_id')->constrained('vendors')->cascadeOnDelete();
                $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->unsignedSmallInteger('commission_bps')->default(0);
                $table->string('pitch', 280)->nullable();
                $table->string('status', 20)->default('pending');
                $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->string('review_note', 280)->nullable();
                $table->unsignedInteger('clicks_count')->default(0);
                $table->unsignedInteger('sales_count')->default(0);
                $table->unsignedBigInteger('paid_total')->default(0);
                $table->timestamps();

                $table->unique(['vendor_id', 'product_id']);
                $table->index(['status', 'created_at']);
                $table->index(['product_id', 'status']);
            });
        }

        if (! Schema::hasTable('reseller_links')) {
            Schema::create('reseller_links', function (Blueprint $table): void {
                $table->id();
                $table->char('uuid', 26)->unique();
                $table->foreignId('reseller_program_id')->constrained('reseller_programs')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('status', 20)->default('active');
                $table->string('channel', 20)->nullable();
                $table->unsignedInteger('clicks_count')->default(0);
                $table->unsignedInteger('sales_count')->default(0);
                $table->timestamps();

                $table->unique(['reseller_program_id', 'user_id']);
                $table->index(['user_id', 'status']);
            });
        }

        if (! Schema::hasTable('reseller_earnings')) {
            Schema::create('reseller_earnings', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('reseller_link_id')->constrained('reseller_links')->cascadeOnDelete();
                $table->foreignId('reseller_program_id')->constrained('reseller_programs')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->foreignId('vendor_id')->nullable()->constrained('vendors')->nullOnDelete();
                $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
                $table->foreignId('order_item_id')->constrained('order_items')->cascadeOnDelete();
                $table->unsignedBigInteger('amount');
                $table->char('currency', 3)->default('ATT');
                $table->unsignedSmallInteger('rate_bps')->default(0);
                $table->string('status', 20)->default('paid');
                $table->foreignId('wallet_transaction_id')->nullable()->constrained('wallet_transactions')->nullOnDelete();
                $table->timestamp('paid_at')->nullable();
                $table->timestamp('reversed_at')->nullable();
                $table->string('hold_note', 280)->nullable();
                $table->timestamps();

                $table->unique(['order_item_id', 'user_id']);
                $table->index(['user_id', 'status']);
                $table->index(['status', 'created_at']);
                $table->index(['reseller_program_id', 'status']);
            });
        }

        if (Schema::hasTable('order_items') && ! Schema::hasColumn('order_items', 'reseller_link_id')) {
            Schema::table('order_items', function (Blueprint $table): void {
                $table->foreignId('reseller_link_id')
                    ->nullable()
                    ->after('contributor_id')
                    ->constrained('reseller_links')
                    ->nullOnDelete();
                $table->unsignedSmallInteger('reseller_bps')->nullable()->after('reseller_link_id');
                $table->unsignedBigInteger('reseller_amount')->default(0)->after('reseller_bps');

                $table->index(['reseller_link_id', 'payout_status']);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('order_items') && Schema::hasColumn('order_items', 'reseller_link_id')) {
            Schema::table('order_items', function (Blueprint $table): void {
                $table->dropIndex(['reseller_link_id', 'payout_status']);
                $table->dropConstrainedForeignId('reseller_link_id');
                $table->dropColumn(['reseller_bps', 'reseller_amount']);
            });
        }

        Schema::dropIfExists('reseller_earnings');
        Schema::dropIfExists('reseller_links');
        Schema::dropIfExists('reseller_programs');
    }
};
