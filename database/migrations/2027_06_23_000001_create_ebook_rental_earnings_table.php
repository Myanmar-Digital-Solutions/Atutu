<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The creator's side of a rental charge. One row per recipient per collected charge:
 * a title with author and translator credits yields two rows, and a title with no
 * credits pays its seller (or contributor) in one. `reversed_amount` carries what an
 * early return clawed back, so a later reversal cannot take more than was credited.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ebook_rental_earnings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rental_id')->constrained('ebook_rentals')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // author | co_author | translator | publisher | seller
            $table->string('role', 24);
            $table->unsignedSmallInteger('share_bps')->default(0);
            $table->unsignedInteger('amount')->default(0);
            $table->unsignedInteger('reversed_amount')->default(0);
            $table->foreignId('wallet_transaction_id')->nullable()->constrained('wallet_transactions')->nullOnDelete();
            $table->foreignId('reversal_transaction_id')->nullable()->constrained('wallet_transactions')->nullOnDelete();
            $table->timestamps();

            $table->index(['rental_id', 'user_id']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ebook_rental_earnings');
    }
};
