<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A member's public income profile. Earnings themselves stay in the wallet
 * ledger; this table only stores the opt-in presentation (headline, chosen
 * income streams, privacy switches and a monthly goal).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('income_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('headline', 120)->nullable();
            $table->json('categories')->nullable();
            $table->boolean('is_public')->default(false);
            $table->boolean('show_amounts')->default(false);
            $table->unsignedBigInteger('monthly_goal')->nullable();
            $table->string('currency', 3)->default('ATT');
            $table->timestamps();

            $table->index(['is_public', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('income_profiles');
    }
};
