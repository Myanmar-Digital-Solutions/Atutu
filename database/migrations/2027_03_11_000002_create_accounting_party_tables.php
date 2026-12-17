<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who a workspace trades with, and the tax it charges them.
 *
 * Parties live inside the workspace and never leave it: they are not `users` and
 * not `businesses` rows, so a merchant's customer list cannot be browsed by
 * anyone else on the platform.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::connection('business')->hasTable('accounting_parties')) {
            Schema::connection('business')->create('accounting_parties', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->string('kind', 20)->default('customer');
                $table->string('identifier', 60)->nullable();
                $table->string('name', 160);
                $table->string('company', 160)->nullable();
                $table->string('tax_registration_number', 60)->nullable();
                $table->text('phone')->nullable();
                $table->text('email')->nullable();
                $table->string('address', 300)->nullable();
                $table->string('city', 80)->nullable();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->foreignId('tax_rate_id')->nullable();
                $table->unsignedTinyInteger('terms_days')->default(0);
                $table->bigInteger('opening_balance')->default(0);
                $table->string('currency', 3)->default('MMK');
                $table->string('status', 20)->default('active');
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['workspace_id', 'kind', 'status']);
                $table->index(['workspace_id', 'name']);
                $table->unique(['workspace_id', 'identifier']);
                $table->index('user_id');
            });
        }

        if (! Schema::connection('business')->hasTable('accounting_tax_rates')) {
            Schema::connection('business')->create('accounting_tax_rates', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->string('name', 60);
                $table->decimal('rate_percent', 7, 3)->default(0);
                $table->string('applies_to', 20)->default('both');
                $table->foreignId('account_id')->nullable()->constrained('accounting_accounts')->nullOnDelete();
                $table->boolean('is_default')->default(false);
                $table->timestamps();

                $table->unique(['workspace_id', 'name']);
            });

            Schema::connection('business')->table('accounting_parties', function (Blueprint $table): void {
                $table->foreign('tax_rate_id')->references('id')->on('accounting_tax_rates')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::connection('business')->dropIfExists('accounting_parties');
        Schema::connection('business')->dropIfExists('accounting_tax_rates');
    }
};
