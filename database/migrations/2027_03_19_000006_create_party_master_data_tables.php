<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Shared master data the suite apps had been denormalizing on the party row.
 *
 * `accounting_parties` is the shared customer/vendor master (CRM, Desk and Books
 * already point at it), but a party carried at most one address and one phone.
 * Multi-address companies, a vendor reachable on Telegram, a customer with three
 * branches — those need rows, not wider columns. Channel values are encrypted at
 * rest with the existing EncryptedPhone/EncryptedEmail casts, so a database dump
 * does not leak a contact book.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::connection('business')->hasTable('party_addresses')) {
            Schema::connection('business')->create('party_addresses', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->foreignId('party_id')->constrained('accounting_parties')->cascadeOnDelete();
                $table->string('kind', 20)->default('other');
                $table->string('line1', 200)->nullable();
                $table->string('line2', 200)->nullable();
                $table->string('city', 120)->nullable();
                $table->string('region', 120)->nullable();
                $table->string('postal_code', 20)->nullable();
                $table->string('country_code', 2)->nullable();
                $table->boolean('is_default')->default(false);
                $table->timestamps();

                $table->index(['workspace_id', 'party_id'], 'party_addresses_party_index');
            });
        }

        if (! Schema::connection('business')->hasTable('party_contact_channels')) {
            Schema::connection('business')->create('party_contact_channels', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->foreignId('party_id')->constrained('accounting_parties')->cascadeOnDelete();
                $table->string('type', 20)->default('phone');
                $table->string('value', 160);
                $table->string('label', 60)->nullable();
                $table->boolean('is_primary')->default(false);
                $table->timestamps();

                $table->index(['workspace_id', 'party_id', 'type'], 'party_contact_channels_party_index');
            });
        }

        if (! Schema::connection('business')->hasTable('price_lists')) {
            Schema::connection('business')->create('price_lists', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->string('name', 120);
                $table->string('currency', 3)->default('MMK');
                $table->foreignId('party_id')->nullable()->constrained('accounting_parties')->nullOnDelete();
                $table->date('starts_at')->nullable();
                $table->date('ends_at')->nullable();
                $table->string('status', 20)->default('active');
                $table->timestamps();

                $table->index(['workspace_id', 'status'], 'price_lists_status_index');
                $table->index(['workspace_id', 'party_id'], 'price_lists_party_index');
            });
        }

        if (! Schema::connection('business')->hasTable('price_list_items')) {
            Schema::connection('business')->create('price_list_items', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('price_list_id')->constrained('price_lists')->cascadeOnDelete();
                $table->unsignedBigInteger('item_id')->nullable();
                $table->bigInteger('unit_amount')->default(0);
                $table->unsignedInteger('min_quantity')->default(1);
                $table->timestamps();

                $table->unique(['price_list_id', 'item_id', 'min_quantity'], 'price_list_items_pair_unique');
                $table->index('item_id', 'price_list_items_item_index');
            });
        }
    }

    public function down(): void
    {
        Schema::connection('business')->dropIfExists('price_list_items');
        Schema::connection('business')->dropIfExists('price_lists');
        Schema::connection('business')->dropIfExists('party_contact_channels');
        Schema::connection('business')->dropIfExists('party_addresses');
    }
};
