<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pointbid_private_offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('marketplace_listing_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('amount_encrypted');
            $table->string('currency', 3)->default('MMK');
            $table->string('message', 500)->nullable();
            $table->string('status', 20)->default('pending');
            $table->timestamp('selected_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamps();

            $table->index(['marketplace_listing_id', 'status']);
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('pointbid_private_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('marketplace_listing_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pointbid_private_offer_id')
                ->nullable()
                ->constrained('pointbid_private_offers')
                ->nullOnDelete();
            $table->foreignId('seller_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('buyer_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 24)->default('awaiting_confirmation');
            $table->text('final_price_encrypted')->nullable();
            $table->string('currency', 3)->default('MMK');
            $table->unsignedSmallInteger('commission_bps')->default(500);
            $table->text('commission_encrypted')->nullable();
            $table->timestamp('seller_confirmed_at')->nullable();
            $table->timestamp('buyer_confirmed_at')->nullable();
            $table->timestamp('confirmation_deadline')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 40)->nullable();
            $table->timestamps();

            $table->index(['marketplace_listing_id', 'status'], 'pointbid_tx_listing_status_index');
            $table->index(['seller_id', 'status'], 'pointbid_tx_seller_status_index');
            $table->index(['buyer_id', 'status'], 'pointbid_tx_buyer_status_index');
            $table->index(['status', 'confirmation_deadline'], 'pointbid_tx_status_deadline_index');
        });

        Schema::create('pointbid_hidden_price_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pointbid_private_transaction_id')
                ->constrained('pointbid_private_transactions', 'id', 'pointbid_ledger_transaction_foreign')
                ->cascadeOnDelete();
            $table->string('kind', 20)->default('recorded');
            $table->text('price_encrypted');
            $table->string('currency', 3)->default('MMK');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->index(['pointbid_private_transaction_id', 'id'], 'pointbid_ledger_transaction_index');
        });

        Schema::create('pointbid_predictions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('marketplace_listing_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 20);
            $table->string('question', 180);
            $table->unsignedBigInteger('threshold')->nullable();
            $table->string('status', 20)->default('open');
            $table->timestamp('closes_at')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->text('hidden_price_encrypted')->nullable();
            $table->unsignedBigInteger('winning_option_id')->nullable();
            $table->unsignedBigInteger('pool_points')->default(0);
            $table->unsignedBigInteger('fee_points')->default(0);
            $table->unsignedSmallInteger('fee_bps')->default(500);
            $table->timestamps();

            $table->index(['marketplace_listing_id', 'status']);
            $table->index(['status', 'closes_at']);
        });

        Schema::create('pointbid_prediction_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pointbid_prediction_id')
                ->constrained('pointbid_predictions')
                ->cascadeOnDelete();
            $table->string('label', 80);
            $table->unsignedBigInteger('min_value')->nullable();
            $table->unsignedBigInteger('max_value')->nullable();
            $table->string('outcome', 20)->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->boolean('is_winning')->default(false);
            $table->timestamps();

            $table->index(['pointbid_prediction_id', 'position'], 'pointbid_option_prediction_position_index');
        });

        Schema::create('pointbid_prediction_stakes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pointbid_prediction_id')
                ->constrained('pointbid_predictions', 'id', 'pointbid_stake_prediction_foreign')
                ->cascadeOnDelete();
            $table->foreignId('pointbid_prediction_option_id')
                ->constrained('pointbid_prediction_options', 'id', 'pointbid_stake_option_foreign')
                ->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('points');
            $table->unsignedSmallInteger('weight_bps')->default(10000);
            $table->unsignedBigInteger('effective_points')->default(0);
            $table->string('status', 20)->default('active');
            $table->unsignedBigInteger('payout_points')->default(0);
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();

            $table->unique(['pointbid_prediction_id', 'user_id'], 'pointbid_stake_prediction_user_unique');
            $table->index(['pointbid_prediction_option_id', 'status'], 'pointbid_stake_option_status_index');
            $table->index(['user_id', 'status'], 'pointbid_stake_user_status_index');
        });

        Schema::create('pointbid_audit_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 80);
            $table->string('subject_type', 80)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['subject_type', 'subject_id']);
            $table->index(['action', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pointbid_audit_events');
        Schema::dropIfExists('pointbid_prediction_stakes');
        Schema::dropIfExists('pointbid_prediction_options');
        Schema::dropIfExists('pointbid_predictions');
        Schema::dropIfExists('pointbid_hidden_price_entries');
        Schema::dropIfExists('pointbid_private_transactions');
        Schema::dropIfExists('pointbid_private_offers');
    }
};
