<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pointbid_auctions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('marketplace_listing_id')->constrained()->cascadeOnDelete();
            $table->foreignId('seller_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 20)->default('open');
            $table->string('currency', 3)->default('MMK');
            $table->unsignedBigInteger('starting_bid');
            $table->unsignedBigInteger('min_increment')->default(1000);
            $table->text('reserve_price_encrypted')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->unsignedBigInteger('current_bid')->nullable();
            $table->unsignedBigInteger('current_bid_id')->nullable();
            $table->unsignedBigInteger('winning_bid_id')->nullable();
            $table->foreignId('winner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('bids_count')->default(0);
            $table->unsignedSmallInteger('extension_count')->default(0);
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('close_reason', 40)->nullable();
            $table->timestamps();

            $table->index(['marketplace_listing_id', 'status']);
            $table->index(['status', 'ends_at']);
            $table->index(['seller_id', 'status']);
            $table->index(['winner_id', 'status']);
        });

        Schema::create('pointbid_auction_bids', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pointbid_auction_id')
                ->constrained('pointbid_auctions')
                ->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('amount');
            $table->string('status', 20)->default('active');
            $table->timestamp('placed_at')->nullable();
            $table->timestamps();

            $table->index(['pointbid_auction_id', 'amount']);
            $table->index(['pointbid_auction_id', 'status']);
            $table->index(['user_id', 'status']);
        });

        Schema::table('pointbid_private_transactions', function (Blueprint $table) {
            $table->foreignId('pointbid_auction_id')
                ->nullable()
                ->after('pointbid_private_offer_id')
                ->constrained('pointbid_auctions')
                ->nullOnDelete();
            $table->index(['pointbid_auction_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('pointbid_private_transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pointbid_auction_id');
        });

        Schema::dropIfExists('pointbid_auction_bids');
        Schema::dropIfExists('pointbid_auctions');
    }
};
