<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A portal link is a door with an expiry, not a second account system.
 *
 * Only the digest is stored, so a leaked row cannot be turned into a working
 * link and the platform never keeps a bearer secret it could hand over. The
 * scope is deliberately narrow: what the party already owes and what they have
 * paid. Nothing here can record a payment, because money moving stays a signed-in
 * merchant or wallet action, never something an unauthenticated page decides.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::connection('business')->hasTable('accounting_portal_links')) {
            return;
        }

        Schema::connection('business')->create('accounting_portal_links', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->foreignId('party_id')->constrained('accounting_parties')->cascadeOnDelete();
            $table->string('label', 120)->nullable();
            $table->char('token_hash', 64)->unique();
            $table->json('scopes');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->unsignedInteger('seen_count')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('revoked_by')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'party_id']);
            $table->index(['workspace_id', 'revoked_at']);
            $table->index('revoked_by');
            $table->index('created_by');
        });
    }

    public function down(): void
    {
        Schema::connection('business')->dropIfExists('accounting_portal_links');
    }
};
